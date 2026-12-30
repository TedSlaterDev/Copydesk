jQuery(function($){

  /* ---- The Copydesk box (post editor) ----
   * One click on "Check this post": a start request (ogm_eqa_check) decides
   * what each part does and counts the check, then each part that runs —
   * typos & grammar, and Editor's Notes — is its own request, sent side by
   * side, so each section fills in as soon as its part finishes. Status
   * checks are free (no AI request): they cover OpenAI background jobs, and
   * requests a proxy stopped waiting for while PHP kept going. */
  var EQA_POLL_MS = 3000, EQA_POLL_TRIES = 200;
  var EQA_WORKING = {
    typos: 'Checking typos and grammar…',
    notes: 'Writing notes… this can take up to a minute.'
  };
  var EQA_STILL = {
    typos: 'The AI is still checking — the result appears here when it’s ready.',
    notes: 'The AI is still writing — the notes appear here when they’re ready.'
  };

  /* 2.7.1: the progress bar, in place of the spinner. The AI says nothing
   * until it's done, so the bar measures time: it fills toward how long a
   * part usually takes on this site (the box's data-usual — or, until a few
   * checks have finished, a guess), EQA_BAR_AT of the way at that time and
   * ever slower after. Past twice that time it says so and just moves. It
   * shows full for a moment when the check ends. */
  var EQA_BAR_MS = 250, EQA_BAR_DONE_MS = 700, EQA_BAR_AT = 0.9;
  var EQA_GUESS = { typos: 15, notes: 45 };
  var EQA_LONG_KNOWN = 'Taking longer than usual — the results appear below when they’re ready.';
  var EQA_LONG_GUESS = 'Still working — the results appear below when they’re ready.';
  var EQA_UNSAVED = 'This post has edits that aren’t saved. Save it, then check — Copydesk checks the saved version.';

  // How far along (0–1) a part is after secs, when it usually takes T (> 0).
  function eqaProgress(secs, T){
    if(secs <= T){ return EQA_BAR_AT * secs / T; }
    return EQA_BAR_AT + (0.98 - EQA_BAR_AT) * (1 - Math.exp(-(secs - T) / T));
  }

  // "a few seconds", "about 25 seconds", "about a minute", "about 3 minutes".
  function eqaAbout(secs){
    secs = Math.max(0, +secs || 0);
    if(secs < 10){ return 'a few seconds'; }
    if(secs < 55){ return 'about ' + (secs < 20 ? Math.round(secs) : Math.round(secs / 5) * 5) + ' seconds'; }
    if(secs < 90){ return 'about a minute'; }
    return 'about ' + Math.round(secs / 60) + ' minutes';
  }

  // The usual times, from data-usual (JSON) or a reply: {} when unreadable.
  function eqaUsual(raw){
    try {
      var u = typeof raw === 'string' ? JSON.parse(raw) : raw;
      return (u && typeof u === 'object') ? u : {};
    } catch(err){ return {}; }
  }

  function eqaPost(data, timeout){
    return $.ajax({ url: OGM_EQA.ajax_url, method: 'POST', dataType: 'json', timeout: timeout || 30000, data: data });
  }

  // 2.12.1: a level's save got no answer, and neither did asking about it.
  var EQA_LEVEL_UNKNOWN = 'Could not reach the server, so this may not have been saved. Reload the page to see the level this post has.';

  // The message a failed request carries, or ''.
  function eqaXhrMessage(xhr){
    var j = xhr && xhr.responseJSON;
    if(j && j.data && j.data.message){ return j.data.message; }
    if(xhr && $.trim(xhr.responseText || '') === '-1'){ return 'Your session expired. Reload the page and try again.'; }
    return '';
  }

  // The host stopped a part's request (HTTP 502 — some hosts stop PHP at ~40 s).
  function eqaKilledMessage(part, t0){
    var secs = Math.max(1, Math.round((Date.now() - t0) / 1000));
    return 'Your server stopped this request after ' + secs + (secs === 1 ? ' second' : ' seconds') +
      ', before the AI finished. Many hosts cap how long a request may run — ' +
      (part === 'notes' ? 'a lower Effort or a faster model' : 'a faster model') + ' in Copydesk → Settings finishes sooner.';
  }

  /* Unsaved edits (2.8.0). A check reads the saved post, so a click with
   * edits that aren't saved yet is held until the writer saves (or chooses
   * to check the saved version anyway). The block editor knows
   * (isEditedPostDirty). In the classic editor TinyMCE's own flag isn't
   * enough: WordPress's autosave clears it every few seconds while the edits
   * are still unsaved. So the box keeps its own copy of the title and text
   * as saved — taken as TinyMCE starts and again a second later, the way
   * core's autosave takes its own (TinyMCE writes the text in its own form,
   * so a copy from before it started would differ from a click's) — and
   * compares on each click. An autosave that writes the
   * post itself (the author's own draft: data-autosave-saves) moves that
   * copy on to what it sent. */
  var eqaSaved = null; // classic editor: {title, content} as saved; null elsewhere

  // The classic editor's title and text now. save() copies TinyMCE into the
  // textarea; set_dirty false keeps the editor's own unsaved flag (and so
  // WordPress's "leave page?" warning) as it was.
  function eqaClassicNow(){
    var ed = null;
    try { ed = window.tinymce && typeof window.tinymce.get === 'function' ? window.tinymce.get('content') : null; } catch(err){}
    try { if(ed && !ed.isHidden()){ ed.save({ set_dirty: false }); } } catch(err){}
    return { title: String($('#title').val() || ''), content: String($('#content').val() || '') };
  }
  function eqaClassicSnap(){ eqaSaved = eqaClassicNow(); }

  function eqaEditorDirty(){
    if(eqaSaved){
      var now = eqaClassicNow();
      return now.title !== eqaSaved.title || now.content !== eqaSaved.content;
    }
    try {
      if(window.wp && wp.data && wp.data.select && wp.data.select('core/editor')){
        return !!wp.data.select('core/editor').isEditedPostDirty();
      }
    } catch(err){}
    return false;
  }

  if($('form#post textarea#content').length){
    eqaClassicSnap();
    // 2.8.1 review: a writer whose last tab was Text opens the post there,
    // and TinyMCE starts only on the first switch to Visual. Edits made
    // before that switch aren't saved, so the copy is retaken in TinyMCE's
    // form only while the text and title still match the saved copy.
    var eqaSnapLater = function(){
      var raw = { title: String($('#title').val() || ''), content: String($('#content').val() || '') };
      if(eqaSaved && (raw.title !== eqaSaved.title || raw.content !== eqaSaved.content)){ return; }
      eqaClassicSnap(); setTimeout(eqaClassicSnap, 1000);
    };
    $(document).on('tinymce-editor-init', function(event, editor){
      if(editor && editor.id === 'content'){ eqaSnapLater(); }
    });
    try {
      var eqaEd = window.tinymce && typeof window.tinymce.get === 'function' ? window.tinymce.get('content') : null;
      if(eqaEd && eqaEd.initialized){ eqaSnapLater(); } // TinyMCE started before this script
    } catch(err){}
    var eqaSending = null;
    $(document).on('before-autosave', function(event, data){
      eqaSending = data ? { title: String(data.post_title || ''), content: String(data.content || '') } : null;
    });
    $(document).on('after-autosave', function(event, data){
      if(eqaSending && data && data.success && $('.ogm-eqa-box[data-autosave-saves="1"]').length){ eqaSaved = eqaSending; }
      eqaSending = null;
    });
  }

  // A limit state, stamped with when it arrived (retry_in counts from then).
  function eqaStamp(lim){ return lim ? $.extend({}, lim, { _at: Date.now() }) : null; }

  // Focus: is el focused; has focus fallen back to the page (a focused
  // button that gets disabled hands focus to <body>)?
  function eqaFocused(el){ try { return !!el && document.activeElement === el; } catch(err){ return false; } }
  function eqaFocusLost(){ try { var a = document.activeElement; return !a || a === document.body; } catch(err){ return false; } }
  // Which control in a section body has focus, so a re-render can put focus
  // back (2.6.1): its place among the body's controls, and (2.12.0) among
  // those of its own kind; null: none.
  var EQA_FOCUSABLE = 'summary, button, a[href]';
  function eqaFocusAt($body){
    var a, at = null, seen = {};
    try { a = document.activeElement; } catch(err){ return null; }
    if(!a || a === document.body){ return null; }
    $body.find(EQA_FOCUSABLE).each(function(i){
      var kind = String(this.className || '');
      seen[kind] = (seen[kind] || 0) + 1;
      if(this === a){ at = { i: i, kind: kind, nth: seen[kind] }; }
    });
    return at;
  }
  // The same control in the new body: the same one of its kind, else the one
  // in its place — but never Write new notes in place of another control
  // (2.12.0): a key meant for Copy would start a paid request.
  function eqaFocusTarget($body, at){
    var same = null, place = null, n = 0;
    $body.find(EQA_FOCUSABLE).each(function(i){
      var kind = String(this.className || '');
      if(kind === at.kind && ++n === at.nth){ same = this; }
      if(i === at.i && kind.indexOf('ogm-eqa-new-notes') === -1){ place = this; }
    });
    return same || place;
  }

  // What a finished part found, for screen readers (the section body isn't a live region).
  function eqaSummary(part, d){
    if(!d){ return ''; }
    if(part === 'typos'){
      if(d.status === 'issues'){ return 'Typos & grammar: ' + (parseInt(d.issues, 10) || 0) + ' to fix.'; }
      if(d.status === 'clean'){ return 'Typos & grammar: clean.'; }
      if(d.status === 'error'){ return 'Typos & grammar: the check didn’t finish.'; }
      return '';
    }
    if(d.status === 'done'){
      // 2.12.0: the Reader connection reading comes with the notes.
      var read = d.connection && d.connection.text ? ' ' + d.connection.text : '';
      var n = parseInt(d.count, 10) || 0, a = parseInt(d.adds, 10) || 0;
      if(a > 0){
        // 2.2.0: paragraphs to add, then any smaller notes.
        var more = n - a;
        return 'Editor’s Notes: ' + a + (a === 1 ? ' paragraph' : ' paragraphs') + ' to add' +
          // 2.5.0: the box folds them under "More suggestions".
          (more > 0 ? ', ' + more + (more === 1 ? ' more suggestion.' : ' more suggestions.') : '.') + read;
      }
      return 'Editor’s Notes: ' + (n ? n + (n === 1 ? ' note.' : ' notes.') : 'no suggestions.') + read;
    }
    if(d.status === 'error'){ return 'Editor’s Notes: the request didn’t finish.'; }
    return '';
  }

  // Block editor: call onSaved after each save that isn't an autosave. (The
  // classic editor reloads the page on save, so the box is fresh anyway.)
  function eqaWatchSaves(onSaved){
    try {
      if(!(window.wp && wp.data && typeof wp.data.subscribe === 'function' && typeof wp.data.select === 'function')){ return; }
    } catch(err){ return; }
    var was = false;
    wp.data.subscribe(function(){
      var now;
      try {
        var ed = wp.data.select('core/editor');
        if(!ed || typeof ed.isSavingPost !== 'function'){ return; }
        now = !!ed.isSavingPost() && !(typeof ed.isAutosavingPost === 'function' && ed.isAutosavingPost());
      } catch(err){ return; }
      if(was && !now){ onSaved(); }
      was = now;
    });
  }

  function eqaBox($box){
    var b = {
      postId: $box.data('post-id'),
      $btn: $box.find('.ogm-eqa-check'),
      $bar: $box.find('.ogm-eqa-progress'),
      $track: $box.find('.ogm-eqa-progress-track'),
      $fill: $box.find('.ogm-eqa-progress-fill'),
      $note: $box.find('.ogm-eqa-progress-note'),
      $status: $box.find('.ogm-eqa-status'),
      $anyway: $box.find('.ogm-eqa-anyway-row'), // 2.8.0: "Check the saved version anyway"
      held: null,                                 // …and the check it would start
      $limit: $box.find('.ogm-eqa-limit'),
      $blanks: $box.find('.ogm-eqa-blanks'),
      running: {},   // part → true until its result is shown
      inflight: {},  // part → true while its own request is open
      starting: false,
      checkId: '',
      limit: null,
      pollTimer: null,
      pollTries: 0,
      retryTimer: null,
      // 2.7.1: the progress bar
      usual: eqaUsual($box.attr('data-usual')),
      since: {},     // part → when it started (ms)
      ran: false,    // a part ran in this check
      failed: false, // …and one ended in an error
      barTimer: null,
      barHideTimer: null,
      barPct: -1,
      barText: null,
      barLong: null,
      // 2.12.0: the Reader connection menu
      levelBusy: false, // a choice is being saved
      levelNext: null,  // …and the newest one made meanwhile
      levelCheck: null, // …and the check clicked meanwhile (its options)
      levelAt: 0,       // 2.12.1: when a choice was last saved here (ms)
      unread: false     // 2.12.1: the notes request ended in an error
    };

    b.section = function(part){ return $box.find('.ogm-eqa-section[data-part="' + part + '"]'); };
    b.say = function(part, msg, isError){
      if(isError && part !== 'connection' && part !== 'videos'){ b.failed = true; } // 2.12.0: saving a level isn't part of a check; 2.13.0: nor are videos
      if(isError && part === 'notes'){ b.unread = true; }
      b.section(part).find('.ogm-eqa-section-status').toggleClass('is-error', !!isError).text(msg || '');
    };
    b.render = function(part, d){
      if(d && typeof d.html === 'string'){
        // 2.6.1: a re-render (after every block-editor save, or a new
        // result) keeps an open "More suggestions" open, and focus that was
        // inside the old body goes to the same control in the new one.
        var $body = b.section(part).find('.ogm-eqa-section-body');
        var wasOpen = !!$body.find('details.ogm-eqa-more').prop('open');
        var focusAt = eqaFocusAt($body);
        $body.html(d.html);
        // 2.7.0: mark the new fixes' words in the post, and give each its
        // Show button, before focus goes back to the same control.
        var marks = typeof window !== 'undefined' ? window.OGM_EQA_MARKS : null;
        if(part === 'typos' && marks){ try { marks.refresh(); } catch(err){} }
        if(wasOpen){ $body.find('details.ogm-eqa-more').prop('open', true); }
        if(focusAt){
          // 2.12.1: with no such control left, the section's title, so focus
          // doesn't fall back to the page. Neither scrolls the page: whoever
          // clicked may be reading further down by now.
          var el = eqaFocusTarget($body, focusAt) || b.section(part).find('.ogm-eqa-section-title').attr('tabindex', '-1').get(0);
          try { if(el && typeof el.focus === 'function'){ el.focus({ preventScroll: true }); } } catch(err){}
        }
      }
      // 2.6.0: the status pill sits in the section title.
      if(d && typeof d.badge === 'string'){ b.section(part).find('.ogm-eqa-section-badge').html(d.badge); }
      // 2.12.0: the Reader connection section shows the notes' reading.
      if(part === 'notes' && d && d.connection){ b.render('connection', d.connection); }
      if(part === 'connection'){ b.syncLevel(d); }
    };
    // 2.12.1: the level menu follows the post's stored level (d.own), which
    // another tab may have changed. Not while a choice made here is being
    // saved or isn't yet, nor just after: a reply already on its way then
    // may have the level from before.
    b.syncLevel = function(d){
      if(!d || d.own === undefined || b.levelBusy || Date.now() - b.levelAt < 5000){ return; }
      var $m = b.section('connection').find('.ogm-eqa-connection-level');
      if(!$m.length || String($m.val()) !== String($m.attr('data-saved') || '0')){ return; }
      $m.val(String(d.own));
      $m.attr('data-saved', String(d.own));
    };
    // A part finished: show its result and announce what it found.
    b.finish = function(part, d){
      if(d && d.status === 'error'){ b.failed = true; if(part === 'notes'){ b.unread = true; } }
      b.render(part, d);
      b.say(part, '');
      b.section(part).find('.ogm-eqa-section-done').text(eqaSummary(part, d));
      b.end(part);
    };
    // since: seconds the part has already been running (a page opened
    // mid-check, or a check that joins a running one).
    b.begin = function(part, since){
      b.running[part] = true;
      b.since[part] = Date.now() - Math.max(0, parseFloat(since) || 0) * 1000;
      b.ran = true;
      b.section(part).addClass('is-running');
      b.section(part).find('.ogm-eqa-section-done').text('');
      // 2.7.1: with a usual time on the bar's line, the notes don't also
      // guess "up to a minute".
      b.say(part, part === 'notes' && b.usual.notes && b.usual.notes.expect > 0 ? 'Writing notes…' : EQA_WORKING[part]);
      if(part === 'notes'){
        b.unread = false;
        b.section('connection').addClass('is-running');
        b.section('connection').find('.ogm-eqa-section-done').text('');
        b.say('connection', 'Comes with Editor’s Notes…');
      }
    };
    b.end = function(part){
      delete b.running[part];
      delete b.inflight[part];
      b.section(part).removeClass('is-running');
      if(part === 'notes'){
        b.section('connection').removeClass('is-running');
        // 2.12.1: the reason is under Editor's Notes; say so where the reading would be.
        if(!b.levelBusy){ b.say('connection', b.unread ? 'Not read this time — see Editor’s Notes below.' : ''); }
      }
      if($.isEmptyObject(b.running)){ b.idle(); }
    };
    b.busy = function(){ b.$btn.prop('disabled', true); b.barStart(); };

    /* The progress bar (2.7.1). It follows the running part that's least
     * far along; its line says how long that part usually takes. */
    b.barStart = function(){
      if(b.barHideTimer){ clearTimeout(b.barHideTimer); b.barHideTimer = null; }
      if(b.barTimer){ clearTimeout(b.barTimer); b.barTimer = null; }
      b.$bar.removeClass('is-done').removeClass('is-long').addClass('is-active').prop('hidden', false);
      b.barPct = -1; b.barText = null; b.barLong = null;
      b.barTick();
    };
    b.barTick = function(){
      b.barTimer = null;
      var now = Date.now(), low = null;
      $.each(b.running, function(part){
        var u = b.usual[part] && b.usual[part].expect > 0 ? b.usual[part] : null;
        var T = u ? +u.expect : (EQA_GUESS[part] || 30);
        var secs = Math.max(0, (now - (b.since[part] || now)) / 1000);
        var p = eqaProgress(secs, T);
        if(!low || p < low.p){ low = { p: p, long: secs > 2 * T, u: u }; }
      });
      b.barDraw(low);
      b.barTimer = setTimeout(b.barTick, EQA_BAR_MS);
    };
    b.barDraw = function(low){
      var long = !!(low && low.long), pct = low ? Math.min(98, Math.round(low.p * 100)) : 0;
      var text = long ? (low.u ? EQA_LONG_KNOWN : EQA_LONG_GUESS) : (low && low.u ? 'Usually takes ' + eqaAbout(low.u.typical) + '.' : '');
      if(long !== b.barLong){
        b.barLong = long;
        b.$bar.toggleClass('is-long', long);
        // Past the usual time the bar has no measure: an indeterminate bar.
        if(long){ b.$track.removeAttr('aria-valuenow').attr('aria-valuetext', text); }
        else { b.$track.removeAttr('aria-valuetext'); b.barPct = -1; }
      }
      if(!long && pct !== b.barPct){ b.barPct = pct; b.$fill.css('width', pct + '%'); b.$track.attr('aria-valuenow', pct); }
      if(text !== b.barText){ b.barText = text; b.$note.text(text); }
    };
    // The check is over: full for a moment, unless nothing ran or a part failed.
    b.barStop = function(ok){
      if(b.barTimer){ clearTimeout(b.barTimer); b.barTimer = null; }
      b.$bar.removeClass('is-active').removeClass('is-long');
      b.$track.removeAttr('aria-valuetext');
      b.barLong = null;
      if(!ok){ b.barHide(); return; }
      b.$bar.addClass('is-done');
      b.barPct = 100; b.$fill.css('width', '100%'); b.$track.attr('aria-valuenow', 100);
      if(b.barText !== ''){ b.barText = ''; b.$note.text(''); }
      b.barHideTimer = setTimeout(b.barHide, EQA_BAR_DONE_MS);
    };
    b.barHide = function(){
      if(b.barHideTimer){ clearTimeout(b.barHideTimer); b.barHideTimer = null; }
      b.$bar.prop('hidden', true).removeClass('is-done');
      b.barPct = 0; b.$fill.css('width', '0%'); b.$track.attr('aria-valuenow', 0);
      if(b.barText !== ''){ b.barText = ''; b.$note.text(''); }
    };
    // The [TK: …] blanks still in the saved post (from a start or status reply).
    b.showBlanks = function(bl){
      if(!bl){ return; }
      var n = parseInt(bl.count, 10) || 0, t = n ? (bl.message || '') : '';
      b.$blanks.prop('hidden', !n);
      if(b.$blanks.text() !== t){ b.$blanks.text(t); } // a live region: only a change is announced
    };
    // After a save (block editor): a free status request (no AI request)
    // refreshes the blanks line and, unless a check is running, the
    // sections, so a result the save made stale says so.
    b.afterSave = function(){
      if(b.held){ b.unhold(); b.$status.text(''); } // saved: the hold's advice is done
      eqaPost({ action: 'ogm_eqa_check_status', nonce: OGM_EQA.check_nonce, post_id: b.postId }).done(function(resp){
        var st = resp && resp.success && resp.data;
        if(!st){ return; }
        b.showBlanks(st.blanks);
        if(b.videos){ b.videos.afterSave(st.videos); }
        if(b.starting || !$.isEmptyObject(b.running) || st.pending){ return; }
        $.each(['typos', 'notes'], function(i, part){
          if(st[part] && b.section(part).length){ b.render(part, st[part]); b.say(part, ''); }
        });
      });
    };
    b.idle = function(){
      b.barStop(b.ran && !b.failed);
      if(b.pollTimer){ clearTimeout(b.pollTimer); b.pollTimer = null; }
      b.applyLimit();
    };

    // Show the limit line and keep the button off until the retry time;
    // then it comes back on by itself. (The server enforces the limit anyway.)
    b.applyLimit = function(){
      var lim = b.limit, limited = !!(lim && lim.limited), lt = limited ? (lim.message || '') : '';
      if(b.retryTimer){ clearTimeout(b.retryTimer); b.retryTimer = null; }
      b.$limit.prop('hidden', !limited);
      if(b.$limit.text() !== lt){ b.$limit.text(lt); } // a live region: only a change is announced
      b.$btn.prop('disabled', limited || b.starting || !$.isEmptyObject(b.running));
      // The check is over: give focus back where it was — to the button, or,
      // while the limit keeps it off, to the limit line — unless it's moved on.
      if(b.hadFocus && !b.starting && $.isEmptyObject(b.running)){
        b.hadFocus = false;
        if(eqaFocusLost()){
          if(!b.$btn.prop('disabled')){ b.$btn.trigger('focus'); }
          else if(limited){ b.$limit.trigger('focus'); }
        }
      }
      if(limited){
        var ms = Math.max(1000, (lim.retry_in || 1) * 1000 - (Date.now() - (lim._at || Date.now())));
        b.retryTimer = setTimeout(function(){
          b.retryTimer = null;
          b.limit = null;
          b.applyLimit();
        }, ms);
      }
    };

    // 2.8.0: hold a check while the editor has unsaved edits; nothing is sent.
    b.hold = function(opts){
      b.held = opts;
      b.$status.removeClass('is-error').text(EQA_UNSAVED);
      b.$anyway.prop('hidden', false);
    };
    b.unhold = function(){
      b.held = null;
      b.$anyway.prop('hidden', true);
    };

    // opts (2.8.0): anyway — check the saved version despite unsaved edits;
    // notes: 'new' — Write new notes; from (2.12.1) — the section it was in.
    b.check = function(opts){
      opts = opts || {};
      if(b.$btn.prop('disabled') || b.starting || !$.isEmptyObject(b.running)){ return; }
      // 2.12.0: a level still being saved — this check starts once it is.
      if(b.levelBusy){ b.levelCheck = opts; return; }
      if(!opts.anyway && eqaEditorDirty()){ b.hold(opts); return; }
      var fresh = opts.notes === 'new';
      b.unhold();
      b.hadFocus = eqaFocused(b.$btn.get(0));
      b.starting = true;
      b.since = {}; b.ran = false; b.failed = false;
      b.busy();
      $box.find('.ogm-eqa-section-status').each(function(){
        if($(this).closest('.ogm-eqa-section').data('part') !== 'videos'){ $(this).removeClass('is-error').text(''); }
      });
      b.$status.removeClass('is-error').text('');

      var data = { action: 'ogm_eqa_check', nonce: OGM_EQA.check_nonce, post_id: b.postId };
      if(fresh){ data.notes = 'new'; }
      eqaPost(data).done(function(resp){
        b.starting = false;
        var d = resp && resp.data;
        if(!(resp && resp.success && d)){
          b.$status.addClass('is-error').text((d && d.message) ? d.message : 'Something went wrong. Please try again.');
          b.idle();
          return;
        }
        b.checkId = d.check_id || '';
        if(d.state && d.state.limit){ b.limit = eqaStamp(d.state.limit); }
        if(d.state){ b.showBlanks(d.state.blanks); }
        if(d.state && d.state.usual){ b.usual = eqaUsual(d.state.usual); }
        $.each(d.parts || {}, function(part, how){
          if(!b.section(part).length){ return; }
          if(how === 'run' || how === 'attach'){
            // Joining a part already running: the bar starts where it is.
            b.begin(part, how === 'attach' && d.state && d.state[part] ? d.state[part].since : 0);
            if(how === 'run'){ b.runPart(part); }
            return;
          }
          // reuse / short / off: nothing is sent — show what's stored.
          if(d.state && d.state[part]){ b.render(part, d.state[part]); }
          if(how === 'reuse'){ b.say(part, 'Unchanged since the last check — no new request needed.'); }
          else if(d.messages && d.messages[part]){ b.say(part, d.messages[part]); }
        });
        if($.isEmptyObject(b.running)){ b.idle(); return; }
        b.watch();
      }).fail(function(xhr){
        b.starting = false;
        var j = xhr && xhr.responseJSON;
        if(j && j.data && j.data.limited && fresh){
          // 2.8.0: new notes are limited, a typo re-check may not be — say
          // so by the button that was clicked (2.12.1: Reader connection has
          // one too) and leave Check this post as it was.
          b.say(opts.from === 'connection' ? 'connection' : 'notes', j.data.message || '');
        } else if(j && j.data && j.data.limited){
          b.limit = eqaStamp(j.data);
        } else {
          b.$status.addClass('is-error').text(eqaXhrMessage(xhr) || 'Could not reach the server. Please try again.');
        }
        b.idle();
      });
    };

    /* This post's Reader connection level (2.12.0), saved as it's chosen.
     * One request at a time, so two quick choices (arrow keys on the menu
     * make one per press) can't be stored in the wrong order: the newest
     * waits for the one before it. A choice that couldn't be saved goes
     * back to the stored one. 2.12.1: a request that got no answer may have
     * been stored all the same, so a free status check asks. */
    b.setLevel = function($sel){
      if(b.levelBusy){ b.levelNext = $sel; return; }
      var level = String($sel.val());
      b.levelBusy = true;
      b.say('connection', 'Saving…');
      b.section('connection').find('.ogm-eqa-section-done').text('');
      var hint = '';
      function stored(own, conn){
        $sel.attr('data-saved', String(own));
        b.levelAt = Date.now();
        hint = (conn && conn.next) || '';
        if(conn){ b.render('connection', conn); }
      }
      function done(error){
        var next = b.levelNext, check = b.levelCheck;
        b.levelBusy = false; b.levelNext = null;
        if(next && String(next.val()) !== level){ b.setLevel(next); return; }
        b.levelCheck = null;
        if(error){
          $sel.val(String($sel.attr('data-saved') || '0'));
          b.say('connection', error, true);
          return;
        }
        b.say('connection', b.running.notes ? 'Saved for the next check.' : 'Saved.');
        if(check){ b.check(check); return; }
        // What the section now says to do, for screen readers.
        if(!b.running.notes){ b.section('connection').find('.ogm-eqa-section-done').text(hint); }
      }
      eqaPost({ action: 'ogm_eqa_connection', nonce: OGM_EQA.check_nonce, post_id: b.postId, level: level }).done(function(resp){
        var d = resp && resp.data;
        if(!(resp && resp.success && d)){ done((d && d.message) ? d.message : 'Not saved. Please choose it again.'); return; }
        stored(d.level, d.connection);
        done('');
      }).fail(function(xhr){
        var msg = eqaXhrMessage(xhr);
        if(msg){ done(msg); return; }
        eqaPost({ action: 'ogm_eqa_check_status', nonce: OGM_EQA.check_nonce, post_id: b.postId }).done(function(resp){
          var st = resp && resp.success && resp.data;
          var conn = st && st.notes && st.notes.connection;
          if(!conn || conn.own === undefined){ done(EQA_LEVEL_UNKNOWN); return; }
          stored(conn.own, conn);
          done(String(conn.own) === level ? '' : 'Could not reach the server, so this wasn’t saved. Please choose it again.');
        }).fail(function(){ done(EQA_LEVEL_UNKNOWN); });
      });
    };

    // One part's own request. A direct request (Claude) can take a while:
    // the timeout outlasts it, and a proxy that gives up first just means
    // the status checks take over.
    b.runPart = function(part){
      var t0 = Date.now(), checkId = b.checkId;
      b.inflight[part] = true;
      eqaPost({ action: 'ogm_eqa_check_' + part, nonce: OGM_EQA.check_nonce, post_id: b.postId, check_id: checkId }, 210000)
        .done(function(resp){
          delete b.inflight[part];
          var d = resp && resp.data;
          if(resp && resp.success && d){
            // 2.8.0: the limit after this part (the start's came before it ran).
            if(d.limit){ b.limit = eqaStamp(d.limit); }
            if(d.pending){ b.say(part, EQA_STILL[part]); b.watch(); return; }
            b.finish(part, d);
            return;
          }
          b.say(part, (d && d.message) ? d.message : 'Something went wrong. Please try again.', true);
          b.end(part);
        })
        .fail(function(xhr, textStatus){
          delete b.inflight[part];
          var msg = eqaXhrMessage(xhr);
          if(msg){ b.say(part, msg, true); b.end(part); return; }
          if(xhr && xhr.status === 502){
            // Nothing is still running: free the part's lock so the next check works.
            $.post(OGM_EQA.ajax_url, { action: 'ogm_eqa_release_lock', kind: part, nonce: OGM_EQA.check_nonce, post_id: b.postId, check_id: checkId });
            b.say(part, eqaKilledMessage(part, t0), true);
            b.end(part);
            return;
          }
          if(textStatus === 'timeout' || (xhr && $.inArray(xhr.status, [0, 503, 504, 524]) !== -1)){
            b.say(part, 'Still working on the server — this updates when it finishes.');
            b.watch();
            return;
          }
          b.say(part, 'Could not reach the server. Please try again.', true);
          b.end(part);
        });
    };

    // Parts still running whose own request has closed: the status checks watch these.
    b.waiting = function(){
      var out = [];
      $.each(b.running, function(part){ if(!b.inflight[part]){ out.push(part); } });
      return out;
    };
    b.watch = function(){
      if(b.pollTimer || !b.waiting().length){ return; }
      b.pollTries = EQA_POLL_TRIES;
      b.pollTimer = setTimeout(b.poll, EQA_POLL_MS);
    };
    b.stopWaiting = function(msg){
      $.each(b.waiting(), function(i, part){ b.say(part, msg, true); b.end(part); });
    };
    // A status check may send a request OpenAI never started again, directly
    // (2.6.3), so it gets up to a minute; one that runs longer is simply
    // repeated — the part shows as running until its result is stored.
    b.poll = function(){
      b.pollTimer = null;
      if(!b.waiting().length){ return; }
      eqaPost({ action: 'ogm_eqa_check_status', nonce: OGM_EQA.check_nonce, post_id: b.postId }, 60000).done(function(resp){
        var st = resp && resp.success && resp.data;
        if(!st){
          b.stopWaiting((resp && resp.data && resp.data.message) ? resp.data.message : 'Something went wrong. Please try again.');
          return;
        }
        if(st.limit){ b.limit = eqaStamp(st.limit); }
        b.showBlanks(st.blanks);
        $.each(b.waiting(), function(i, part){
          var d = st[part];
          if(d && d.pending){ return; }
          b.finish(part, d);
        });
        b.next();
      }).fail(function(xhr){
        var msg = eqaXhrMessage(xhr);
        if(msg){ b.stopWaiting(msg); return; }
        b.next(); // a failed status check is simply repeated
      });
    };
    b.next = function(){
      if(!b.waiting().length){ return; }
      if(--b.pollTries <= 0){
        b.stopWaiting('Still working — reload the page in a minute to see the result.');
        return;
      }
      b.pollTimer = setTimeout(b.poll, EQA_POLL_MS);
    };

    return b;
  }

  /* ---- Videos (2.13.0) ----
   * Find videos is a request of its own, never part of a check: a start
   * (ogm_eqa_find_videos: may it run, and count it), then the search
   * (ogm_eqa_check_videos), then status checks while OpenAI works on it in
   * the background or a proxy gave up waiting. It has its own limit, and a
   * check can run at the same time. */
  var EQA_VIDEOS_WORKING = 'Searching, then checking what turns up… this can take a minute or two. You can keep writing.';
  var EQA_VIDEOS_UNSAVED = 'This post has edits that aren’t saved. Save it first, so Copydesk searches for the story as it is now.';

  function eqaVideos($box, b){
    var $sec = b.section('videos');
    if(!$sec.length){ return null; }
    var v = {
      $btn: $sec.find('.ogm-eqa-find-videos'),
      $spin: $sec.find('.spinner'),
      $anyway: $sec.find('.ogm-eqa-videos-anyway-row'),
      $limit: $sec.find('.ogm-eqa-videos-limit'),
      busy: false, tries: 0, grace: 0, limitTimer: null, hadFocus: false, held: false
    };

    v.start = function(hadFocus){
      v.busy = true;
      v.hadFocus = !!hadFocus;
      v.$btn.prop('disabled', true);
      v.$spin.addClass('is-active');
      $sec.addClass('is-running');
      $sec.find('.ogm-eqa-section-done').text('');
      b.say('videos', EQA_VIDEOS_WORKING);
    };
    // Over: say why if it failed, else show what came (d: the section's
    // state). lim: a limit that came by itself.
    v.stop = function(d, error, lim){
      v.busy = false;
      v.$spin.removeClass('is-active');
      $sec.removeClass('is-running');
      if(d){ b.render('videos', d); $sec.find('.ogm-eqa-section-done').text(d.text || ''); }
      b.say('videos', error || '', !!error);
      v.applyLimit(d ? eqaStamp(d.limit) : lim);
      if(v.hadFocus && eqaFocusLost()){
        try { (v.$btn.prop('disabled') ? v.$limit : v.$btn).get(0).focus({ preventScroll: true }); } catch(err){}
      }
      v.hadFocus = false;
    };
    // At the limit: off until the retry time, saying so on a line of its own,
    // which Copy link's message can't replace (2.13.1).
    v.applyLimit = function(lim){
      if(v.limitTimer){ clearTimeout(v.limitTimer); v.limitTimer = null; }
      var limited = !!(lim && lim.limited);
      v.$btn.prop('disabled', limited || v.busy);
      if(limited && lim.message){ v.$limit.text(lim.message); }
      v.$limit.prop('hidden', !limited);
      if(!limited){ return; }
      v.limitTimer = setTimeout(function(){
        var had = eqaFocused(v.$limit.get(0));
        v.applyLimit(null);
        if(had && !v.busy){ try { v.$btn.get(0).focus({ preventScroll: true }); } catch(err){} }
      }, Math.max(1000, (lim.retry_in || 1) * 1000));
    };
    v.hold = function(on){ v.held = on; v.$anyway.prop('hidden', !on); };

    v.find = function(anyway){
      if(v.busy || v.$btn.prop('disabled')){ return; }
      if(!anyway && eqaEditorDirty()){ v.hold(true); b.say('videos', EQA_VIDEOS_UNSAVED); return; }
      // Read before the row with the pressed button goes (2.13.1).
      var had = eqaFocused(v.$btn.get(0)) || eqaFocused(v.$anyway.find('.ogm-eqa-videos-anyway').get(0));
      v.hold(false);
      v.start(had);
      eqaPost({ action: 'ogm_eqa_find_videos', nonce: OGM_EQA.check_nonce, post_id: b.postId }).done(function(resp){
        var d = resp && resp.data;
        if(!(resp && resp.success && d)){ v.stop(null, (d && d.message) ? d.message : 'Something went wrong. Please try again.'); return; }
        if(!d.check_id){ v.watch(); return; } // a search someone else started: wait for that one
        v.run(d.check_id);
      }).fail(function(xhr){
        var j = xhr && xhr.responseJSON;
        if(j && j.data && j.data.limited){ v.stop(null, '', j.data); return; }
        v.stop(null, eqaXhrMessage(xhr) || 'Could not reach the server. Please try again.');
      });
    };
    v.run = function(checkId){
      var t0 = Date.now();
      eqaPost({ action: 'ogm_eqa_check_videos', nonce: OGM_EQA.check_nonce, post_id: b.postId, check_id: checkId }, 210000).done(function(resp){
        var d = resp && resp.data;
        if(!(resp && resp.success && d)){ v.stop(null, (d && d.message) ? d.message : 'Something went wrong. Please try again.'); return; }
        if(d.pending){ v.watch(); return; }
        v.stop(d);
      }).fail(function(xhr, textStatus){
        // Someone else clicked in the same moment, and theirs is the one that
        // runs (2.13.1): wait for it. It may not have begun yet.
        if(xhr && xhr.status === 409){ v.watch(1); return; }
        var msg = eqaXhrMessage(xhr);
        if(msg){ v.stop(null, msg); return; }
        if(xhr && xhr.status === 502){
          $.post(OGM_EQA.ajax_url, { action: 'ogm_eqa_release_lock', kind: 'videos', nonce: OGM_EQA.check_nonce, post_id: b.postId, check_id: checkId });
          v.stop(null, eqaKilledMessage('videos', t0));
          return;
        }
        if(textStatus === 'timeout' || (xhr && $.inArray(xhr.status, [0, 503, 504, 524]) !== -1)){ v.watch(); return; }
        v.stop(null, 'Could not reach the server. Please try again.');
      });
    };
    v.watch = function(grace){ v.grace = grace || 0; v.tries = EQA_POLL_TRIES; setTimeout(v.poll, EQA_POLL_MS); };
    v.again = function(){
      if(--v.tries <= 0){ v.stop(null, 'Still working — reload the page in a minute to see the result.'); return; }
      setTimeout(v.poll, EQA_POLL_MS);
    };
    v.poll = function(){
      eqaPost({ action: 'ogm_eqa_check_status', nonce: OGM_EQA.check_nonce, post_id: b.postId, part: 'videos' }, 60000).done(function(resp){
        var st = resp && resp.success && resp.data && resp.data.videos;
        if(!st){ v.stop(null, (resp && resp.data && resp.data.message) ? resp.data.message : 'Something went wrong. Please try again.'); return; }
        if(st.pending){ v.grace = 0; v.again(); return; }
        if(v.grace-- > 0){ v.again(); return; }
        v.stop(st);
      }).fail(function(xhr){
        var msg = eqaXhrMessage(xhr);
        if(msg){ v.stop(null, msg); return; }
        v.again(); // a failed status check is simply repeated
      });
    };
    // After a save: a search it made out of date says so.
    v.afterSave = function(d){
      if(v.held){ v.hold(false); b.say('videos', ''); }
      if(d && !v.busy && !d.pending){ b.render('videos', d); }
    };

    var retry = parseInt(v.$btn.attr('data-retry-in'), 10);
    if(retry > 0){ v.applyLimit({ limited: true, retry_in: retry }); }
    if($sec.attr('data-pending')){ v.start(); v.tries = EQA_POLL_TRIES; v.poll(); } // e.g. a reload mid-search
    return v;
  }

  $('.ogm-eqa-box').each(function(){
    var $box = $(this), b = eqaBox($box);
    $box.data('eqa', b);
    b.videos = eqaVideos($box, b);
    var retry = parseInt(b.$btn.attr('data-retry-in'), 10);
    if(retry > 0){ b.limit = eqaStamp({ limited: true, retry_in: retry, message: b.$limit.text() }); }
    // A part was still running when the page loaded (e.g. a reload mid-check):
    // watch for its result.
    $box.find('.ogm-eqa-section[data-pending="1"]').each(function(){
      if($(this).data('part') !== 'videos'){ b.begin($(this).data('part'), $(this).attr('data-since')); }
    });
    if(!$.isEmptyObject(b.running)){
      b.busy();
      b.pollTries = EQA_POLL_TRIES;
      b.poll();
    } else {
      b.applyLimit();
    }
    eqaWatchSaves(b.afterSave);
  });

  $(document).on('click', '.ogm-eqa-check', function(e){
    e.preventDefault();
    var b = $(this).closest('.ogm-eqa-box').data('eqa');
    if(b){ b.check(); }
  });
  // 2.8.0: check the saved version despite unsaved edits (the held check).
  $(document).on('click', '.ogm-eqa-anyway', function(e){
    e.preventDefault();
    var b = $(this).closest('.ogm-eqa-box').data('eqa');
    if(b){ b.check($.extend({}, b.held || {}, { anyway: true })); }
  });
  // 2.8.0: notes are kept on a re-check; this asks for a fresh set.
  $(document).on('click', '.ogm-eqa-new-notes', function(e){
    e.preventDefault();
    var b = $(this).closest('.ogm-eqa-box').data('eqa');
    if(b){ b.check({ notes: 'new', from: $(this).closest('.ogm-eqa-section').data('part') }); }
  });

  // 2.13.0: videos.
  $(document).on('click', '.ogm-eqa-find-videos, .ogm-eqa-videos-anyway', function(e){
    e.preventDefault();
    var b = $(this).closest('.ogm-eqa-box').data('eqa');
    if(b && b.videos){ b.videos.find($(this).hasClass('ogm-eqa-videos-anyway')); }
  });
  $(document).on('click', '.ogm-eqa-copy-link', function(e){
    e.preventDefault();
    var $btn = $(this), link = $btn.attr('data-link') || '', after = parseInt($btn.attr('data-after'), 10) || 0;
    var b = $btn.closest('.ogm-eqa-box').data('eqa');
    function say(msg){ if(b){ b.say('videos', msg + (b.videos && b.videos.busy ? ' Still searching…' : '')); } }
    if(!link){ return; }
    eqaCopy(link, function(){
      try { $btn.trigger('focus'); } catch(err){}
      var $label = $btn.find('.ogm-eqa-copy-label'), t = $btn.data('eqa-timer');
      if(t){ clearTimeout(t); }
      $label.text('Copied');
      $btn.data('eqa-timer', setTimeout(function(){ $btn.data('eqa-timer', 0); $label.text('Copy link'); }, 2000));
      say('Link copied. Paste it on a line of its own' + (after ? ' after paragraph ' + after : '') + ', and WordPress shows the video there.');
    }, function(){ say('Couldn’t copy it. The link is ' + link); });
  });

  // 2.12.0: this post's own Reader connection level.
  $(document).on('change', '.ogm-eqa-connection-level', function(){
    var b = $(this).closest('.ogm-eqa-box').data('eqa');
    if(b){ b.setLevel($(this)); }
  });

  /* ---- The Posts list: Check a post never checked (2.10.0) ----
   * Its Typos & grammar cell (.ogm-eqa-col) has a Check button. A click runs
   * typos & grammar only — the box's Check this post writes the notes, and
   * reuses this result while the post is unchanged — with the box's own
   * requests: the start (only: typos), the part, and free status checks
   * while an OpenAI background job runs or a proxy gave up waiting. Each
   * reply carries the post's new cell (cell: 1), which replaces the old one.
   * One check at a time on the page: later clicks wait their turn. While a
   * button waits or runs it is aria-disabled, not disabled, so a keyboard
   * user's focus stays on it; when the new cell replaces it, focus moves to
   * the cell — unless it has gone somewhere else meanwhile.
   * 2.10.1 review: a Quick Edit save redraws its row — a new cell, a new
   * Check — so each step finds the post's cell as the page has it now, and
   * a Check on a post already waiting or running joins that check. */
  var eqaList = { queue: [], busy: false, ids: {} };

  function eqaSpeak(msg){
    try { if(window.wp && wp.a11y && typeof wp.a11y.speak === 'function'){ wp.a11y.speak(msg); } } catch(err){}
  }

  // The post's cell on the page now, else the one we had.
  function eqaListCell(postId, $old){
    var $live = $('.ogm-eqa-col').filter(function(){ return $(this).attr('data-post-id') === postId; });
    return $live.length ? $live.first() : $old;
  }

  function eqaListNext(){
    if(eqaList.busy || !eqaList.queue.length){ return; }
    eqaList.busy = true;
    var $col = eqaList.queue.shift(), postId = $col.attr('data-post-id');
    eqaList.ids[postId] = 'running';
    eqaListCheck($col, function(){
      delete eqaList.ids[postId];
      eqaList.busy = false;
      eqaListNext();
    });
  }

  function eqaListCheck($col, done){
    var postId = $col.attr('data-post-id'), title = $col.attr('data-title') || '';
    var tries = EQA_POLL_TRIES, ended = false;
    // Says msg in the post's cell (its button kept off) — the cell as it is now.
    function say(msg, isError){
      $col = eqaListCell(postId, $col);
      title = $col.attr('data-title') || title;
      $col.find('.ogm-eqa-col-check').attr('aria-disabled', 'true');
      $col.find('.ogm-eqa-col-status').toggleClass('is-error', !!isError).text(msg);
    }
    // Ended with no new cell: say why, and offer the button again.
    function stop(msg){
      if(ended){ return; }
      ended = true;
      say(msg, true);
      $col.find('.ogm-eqa-col-check').removeAttr('aria-disabled');
      eqaSpeak(title + ': ' + msg);
      done();
    }
    function finish(d){
      if(ended){ return; }
      if(!d || typeof d.cell !== 'string' || $.trim(d.cell) === ''){ stop('Checked — reload the page to see the result.'); return; }
      // Nothing stored after all: a newer check of the post took over (a 409
      // on the part) and never ran. The cell would only offer Check again.
      if(d.cell.indexOf('ogm-eqa-col-check') !== -1){ stop('Not checked — click Check to try again.'); return; }
      ended = true;
      var $new = $($.parseHTML($.trim(d.cell)));
      $col = eqaListCell(postId, $col);
      title = $col.attr('data-title') || title;
      $col.replaceWith($new);
      if(eqaFocusLost()){
        $new.attr('tabindex', '-1');
        try { $new.get(0).focus({ preventScroll: true }); } catch(err){}
      }
      eqaSpeak(title + ': ' + (d.cell_text || 'checked'));
      done();
    }
    function later(){
      if(--tries <= 0){ stop('Still working — reload the page in a minute to see the result.'); return; }
      say('Still checking…');
      setTimeout(poll, EQA_POLL_MS);
    }
    function poll(){
      eqaPost({ action: 'ogm_eqa_check_status', nonce: OGM_EQA.check_nonce, post_id: postId, cell: 1 }, 60000).done(function(resp){
        var st = resp && resp.success && resp.data;
        if(!st){ stop((resp && resp.data && resp.data.message) ? resp.data.message : 'Something went wrong. Please try again.'); return; }
        if(st.typos && st.typos.pending){ later(); return; }
        finish(st);
      }).fail(function(xhr){
        var msg = eqaXhrMessage(xhr);
        if(msg){ stop(msg); return; }
        later(); // a failed status check is simply repeated
      });
    }
    function runPart(checkId){
      var t0 = Date.now();
      eqaPost({ action: 'ogm_eqa_check_typos', nonce: OGM_EQA.check_nonce, post_id: postId, check_id: checkId, cell: 1 }, 210000).done(function(resp){
        var d = resp && resp.data;
        if(!(resp && resp.success && d)){ stop((d && d.message) ? d.message : 'Something went wrong. Please try again.'); return; }
        if(d.pending){ later(); return; }
        finish(d);
      }).fail(function(xhr, textStatus){
        // 2.10.1 review: refused as superseded — another editor's Check of
        // this post a moment later is the newer check and runs the same
        // typos — so wait for its result, as for a check running elsewhere.
        if(xhr && xhr.status === 409){ later(); return; }
        var msg = eqaXhrMessage(xhr);
        if(msg){ stop(msg); return; }
        if(xhr && xhr.status === 502){
          // Nothing is still running: free the part's lock so the next check works.
          $.post(OGM_EQA.ajax_url, { action: 'ogm_eqa_release_lock', kind: 'typos', nonce: OGM_EQA.check_nonce, post_id: postId, check_id: checkId });
          stop(eqaKilledMessage('typos', t0));
          return;
        }
        if(textStatus === 'timeout' || (xhr && $.inArray(xhr.status, [0, 503, 504, 524]) !== -1)){ later(); return; }
        stop('Could not reach the server. Please try again.');
      });
    }

    say('Checking…');
    eqaPost({ action: 'ogm_eqa_check', nonce: OGM_EQA.check_nonce, post_id: postId, only: 'typos', cell: 1 }).done(function(resp){
      var d = resp && resp.data;
      if(!(resp && resp.success && d)){ stop((d && d.message) ? d.message : 'Something went wrong. Please try again.'); return; }
      var how = d.parts && d.parts.typos;
      if(how === 'run'){ runPart(d.check_id); return; }
      if(how === 'attach'){ later(); return; } // another check of this post is running: wait for its result
      finish(d); // reused: the stored result, nothing sent
    }).fail(function(xhr){
      stop(eqaXhrMessage(xhr) || 'Could not reach the server. Please try again.');
    });
  }

  $(document).on('click', '.ogm-eqa-col-check', function(e){
    e.preventDefault();
    var $btn = $(this), $col = $btn.closest('.ogm-eqa-col');
    if(!$col.length || $btn.attr('aria-disabled') === 'true'){ return; }
    var postId = $col.attr('data-post-id'), $say = $col.find('.ogm-eqa-col-status').removeClass('is-error');
    $btn.attr('aria-disabled', 'true');
    // A row Quick Edit redrew while its post's check waits or runs: that check.
    if(eqaList.ids[postId]){ $say.text(eqaList.ids[postId] === 'running' ? 'Checking…' : 'Waiting…'); return; }
    eqaList.ids[postId] = 'waiting';
    $say.text(eqaList.busy ? 'Waiting…' : 'Checking…');
    eqaList.queue.push($col);
    eqaListNext();
  });

  /* ---- Copy a note's suggested wording (2.1.0) ----
   * The Clipboard API needs a secure context (HTTPS or localhost); on plain
   * HTTP, or when it refuses, a hidden textarea + execCommand('copy'). If
   * both fail, the text is selected for the writer to copy by hand. */
  function eqaCopy(text, ok, failed){
    function viaTextarea(){
      var done = false, ta = null, prev = null;
      try { prev = document.activeElement; } catch(err){}
      try {
        ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '0';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        done = !!(document.execCommand && document.execCommand('copy'));
      } catch(err){ done = false; }
      try { if(ta && ta.parentNode){ ta.parentNode.removeChild(ta); } } catch(err){}
      // The textarea took focus; give it back (e.g. to the Copy button).
      try { if(prev && prev !== document.body && typeof prev.focus === 'function'){ prev.focus(); } } catch(err){}
      if(done){ ok(); } else { failed(); }
    }
    var clip = null;
    try { clip = navigator.clipboard; } catch(err){}
    if(clip && typeof clip.writeText === 'function'){
      var p;
      try { p = clip.writeText(text); } catch(err){ viaTextarea(); return; }
      if(p && typeof p.then === 'function'){ p.then(ok, viaTextarea); } else { ok(); }
      return;
    }
    viaTextarea();
  }

  $(document).on('click', '.ogm-eqa-copy', function(e){
    e.preventDefault();
    var $btn = $(this);
    // 2.6.0: a draft's Copy sits in its card's top line, outside the wording.
    var $text = $btn.closest('.ogm-eqa-note').find('.ogm-eqa-note-wording-text');
    // A drafted paragraph (2.2.0) carries its exact text, paragraph break
    // included, in data-copy; other wording is the shown text.
    var draft = $btn.attr('data-copy');
    var text = draft ? $.trim(draft) : $.trim($text.text());
    var label = $btn.data('eqa-label');
    if(!label){ label = $btn.attr('aria-label') || 'Copy suggested wording'; $btn.data('eqa-label', label); }
    var b = $btn.closest('.ogm-eqa-box').data('eqa');
    // Its section's status line (2.12.0: Reader connection's own), unless a
    // new check is writing notes.
    var part = $btn.closest('.ogm-eqa-section').data('part') === 'connection' ? 'connection' : 'notes';
    function say(msg){ if(b && !b.running.notes){ b.say(part, msg); } }
    if(!text){ return; }
    eqaCopy(text, function(){
      try { $btn.trigger('focus'); } catch(err){}
      var t = $btn.data('eqa-timer');
      if(t){ clearTimeout(t); }
      $btn.text('Copied').attr('aria-label', 'Copied');
      $btn.data('eqa-timer', setTimeout(function(){
        $btn.data('eqa-timer', 0);
        $btn.text('Copy').attr('aria-label', label);
      }, 2000));
      say(/\[TK:/i.test(text) ? 'Copied. Fill in the [TK: …] blanks before you publish.' : (draft ? 'Copied. Edit it and check every fact before you publish.' : 'Copied.'));
    }, function(){
      try {
        var r = document.createRange(), sel = window.getSelection();
        r.selectNodeContents($text.get(0));
        sel.removeAllRanges();
        sel.addRange(r);
      } catch(err){}
      say('Press Ctrl+C (⌘C on a Mac) to copy.');
    });
  });

  /* ---- Refresh a provider's model list (Settings page) ---- */
  $(document).on('click', '.ogm-eqa-refresh', function(e){
    e.preventDefault();
    var $btn = $(this);
    var provider = $btn.data('provider');
    var $select = $('#' + $btn.data('target'));
    var $status = $btn.siblings('.ogm-eqa-refresh-status').first();

    $btn.prop('disabled', true);
    $status.removeClass('ogm-eqa-refresh-error').text('Refreshing…');

    $.post(OGM_EQA.ajax_url, {
      action: 'ogm_eqa_refresh_models',
      nonce: OGM_EQA.refresh_nonce,
      provider: provider
    }).done(function(resp){
      if(resp && resp.success && resp.data && resp.data.models){
        var current = $select.val();
        var models = resp.data.models.slice();
        var rec = resp.data.recommended || $select.data('recommended') || '';
        // Keep the currently-saved model selectable even if the refresh
        // didn't return it (mirrors the server-side get_model_choices()).
        if(current && models.indexOf(current) === -1){
          models.unshift(current);
        }
        $select.empty();
        $.each(models, function(i, id){
          $select.append($('<option/>').val(id).text(id === rec ? id + ' — recommended' : id));
        });
        if(current){ $select.val(current); }
        // New effort levels for the new list (the old map still covers a kept model).
        $select.data('effort-map', $.extend({}, $select.data('effort-map') || {}, resp.data.effort || {}));
        eqaSyncEffort($select);
        // 2.8.0: and the price line for each listed model.
        var $price = $select.closest('td').find('.ogm-eqa-price');
        if($price.length){ $price.data('prices', $.extend({}, $price.data('prices') || {}, resp.data.prices || {})); }
        eqaSyncPrice($select);
        $status.text(resp.data.message || 'Refreshed.');
      } else {
        var m = (resp && resp.data && resp.data.message) ? resp.data.message : 'Refresh failed.';
        $status.addClass('ogm-eqa-refresh-error').text(m);
      }
    }).fail(function(xhr){
      var msg = 'Refresh failed.';
      if(xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message){
        msg = xhr.responseJSON.data.message;
      }
      $status.addClass('ogm-eqa-refresh-error').text(msg);
    }).always(function(){
      $btn.prop('disabled', false);
    });
  });

  /* ---- Settings: the effort dropdown lists only what the chosen model accepts ---- */
  var EQA_EFFORT_ORDER = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];
  // Nearest supported level; ties go to the lower (cheaper) one — mirrors
  // the server's nearest_effort(), which also clamps on save.
  function eqaNearestEffort(levels, want){
    if(levels.indexOf(want) !== -1){ return want; }
    var w = EQA_EFFORT_ORDER.indexOf(want), best = levels[0];
    $.each(levels, function(i, l){
      if(Math.abs(EQA_EFFORT_ORDER.indexOf(l) - w) < Math.abs(EQA_EFFORT_ORDER.indexOf(best) - w)){ best = l; }
    });
    return best;
  }
  function eqaSyncEffort($model){
    var $eff = $('#' + $model.data('effort-target'));
    if(!$eff.length){ return; }
    var levels = ($model.data('effort-map') || {})[$model.val()];
    if(!$.isArray(levels)){ return; } // not in the map: leave the server's rendering alone
    var labels = $eff.data('labels') || {};
    var cur = $eff.val() || '';
    $eff.empty().append($('<option/>').val('').text(labels[''] || 'Auto'));
    $.each(levels, function(i, l){
      $eff.append($('<option/>').val(l).text(labels[l] || l));
    });
    $eff.val(cur === '' || !levels.length ? '' : eqaNearestEffort(levels, cur));
    $eff.prop('disabled', !levels.length);
    $eff.closest('td').find('.ogm-eqa-effort-none').prop('hidden', levels.length > 0);
  }
  /* ---- Settings: the price line and fields under the model (2.8.0) ---- */
  function eqaSyncPrice($model){
    var $p = $model.closest('td').find('.ogm-eqa-price');
    if(!$p.length){ return; }
    var v = ($p.data('prices') || {})[$model.val()];
    if(!v){ return; } // not in the map: leave the server's rendering alone
    $p.find('.ogm-eqa-price-line').text(v.line || '').toggleClass('is-warning', !!v.warn);
    var $f = $p.find('input');
    $f.eq(0).val(v['in'] || '').attr('placeholder', v.pin || '');
    $f.eq(1).val(v.out || '').attr('placeholder', v.pout || '');
  }
  $(document).on('change', '.ogm-eqa-model-select', function(){ eqaSyncEffort($(this)); eqaSyncPrice($(this)); });

  /* ---- Settings: show only the selected provider's key + model rows ---- */
  function eqaSyncProvider(){
    var $sel = $('#ogm-eqa-provider');
    if(!$sel.length) return;
    var val = $sel.val();
    $('.ogm-eqa-provider-row').each(function(){
      $(this).css('display', $(this).attr('data-provider') === val ? '' : 'none');
    });
  }
  $(document).on('change', '#ogm-eqa-provider', eqaSyncProvider);
  eqaSyncProvider();

  /* ---- Settings: the Reader connection slider's level, in words (2.12.0) ---- */
  $(document).on('input change', '#ogm-eqa-connection', function(){
    var $r = $(this), l = ($r.data('levels') || {})[$r.val()];
    if(!l){ return; }
    $r.attr('aria-valuetext', l.name);
    $r.closest('td').find('.ogm-eqa-connection-name').text(l.name);
    $('#ogm-eqa-connection-about').text(l.about);
  });

  /* ---- Settings: reset the typo & grammar instructions to the default ---- */
  $(document).on('click', '.ogm-eqa-reset-instructions', function(e){
    e.preventDefault();
    if(!OGM_EQA.default_instructions) return;
    $('#ogm-eqa-instructions').val(OGM_EQA.default_instructions);
    // Reflect the state badge immediately (it becomes official on Save).
    $('.ogm-eqa-instructions-state').html('<span class="ogm-eqa-badge ogm-eqa-badge-good">default</span>');
  });

  /* ---- Settings: reset the Editor's Notes prompt to the default ---- */
  $(document).on('click', '.ogm-eqa-reset-notes-instructions', function(e){
    e.preventDefault();
    if(!OGM_EQA.default_notes_instructions) return;
    $('#ogm-eqa-notes-instructions').val(OGM_EQA.default_notes_instructions);
    $('.ogm-eqa-notes-instructions-state').html('<span class="ogm-eqa-badge ogm-eqa-badge-good">default</span>');
  });

});
