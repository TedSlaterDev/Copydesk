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

  function eqaPost(data, timeout){
    return $.ajax({ url: OGM_EQA.ajax_url, method: 'POST', dataType: 'json', timeout: timeout || 30000, data: data });
  }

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

  // True when the editor holds changes that aren't saved yet — a check reads
  // the saved post, so the writer should know their latest edits are left out.
  function eqaEditorDirty(){
    try {
      if(window.wp && wp.data && wp.data.select && wp.data.select('core/editor')){
        return !!wp.data.select('core/editor').isEditedPostDirty();
      }
    } catch(err){}
    try {
      if(window.wp && wp.autosave && wp.autosave.server && typeof wp.autosave.server.postChanged === 'function'){
        return !!wp.autosave.server.postChanged();
      }
    } catch(err){}
    return false;
  }

  // A limit state, stamped with when it arrived (retry_in counts from then).
  function eqaStamp(lim){ return lim ? $.extend({}, lim, { _at: Date.now() }) : null; }

  // Focus: is el focused; has focus fallen back to the page (a focused
  // button that gets disabled hands focus to <body>)?
  function eqaFocused(el){ try { return !!el && document.activeElement === el; } catch(err){ return false; } }
  function eqaFocusLost(){ try { var a = document.activeElement; return !a || a === document.body; } catch(err){ return false; } }
  // Which control in a section body has focus, counted among its
  // focusable controls (-1: none), so a re-render can put focus back (2.6.1).
  var EQA_FOCUSABLE = 'summary, button, a[href]';
  function eqaFocusAt($body){
    var a, at = -1;
    try { a = document.activeElement; } catch(err){ return -1; }
    if(!a || a === document.body){ return -1; }
    $body.find(EQA_FOCUSABLE).each(function(i){ if(this === a){ at = i; } });
    return at;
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
      var n = parseInt(d.count, 10) || 0, a = parseInt(d.adds, 10) || 0;
      if(a > 0){
        // 2.2.0: paragraphs to add, then any smaller notes.
        var more = n - a;
        return 'Editor’s Notes: ' + a + (a === 1 ? ' paragraph' : ' paragraphs') + ' to add' +
          // 2.5.0: the box folds them under "More suggestions".
          (more > 0 ? ', ' + more + (more === 1 ? ' more suggestion.' : ' more suggestions.') : '.');
      }
      return 'Editor’s Notes: ' + (n ? n + (n === 1 ? ' note.' : ' notes.') : 'no suggestions.');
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
      $spin: $box.find('.ogm-eqa-actions .spinner'),
      $status: $box.find('.ogm-eqa-status'),
      $limit: $box.find('.ogm-eqa-limit'),
      $blanks: $box.find('.ogm-eqa-blanks'),
      running: {},   // part → true until its result is shown
      inflight: {},  // part → true while its own request is open
      starting: false,
      checkId: '',
      limit: null,
      pollTimer: null,
      pollTries: 0,
      retryTimer: null
    };

    b.section = function(part){ return $box.find('.ogm-eqa-section[data-part="' + part + '"]'); };
    b.say = function(part, msg, isError){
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
        if(wasOpen){ $body.find('details.ogm-eqa-more').prop('open', true); }
        if(focusAt >= 0){
          var el = $body.find(EQA_FOCUSABLE).get(focusAt);
          try { if(el && typeof el.focus === 'function'){ el.focus(); } } catch(err){}
        }
      }
      // 2.6.0: the status pill sits in the section title.
      if(d && typeof d.badge === 'string'){ b.section(part).find('.ogm-eqa-section-badge').html(d.badge); }
    };
    // A part finished: show its result and announce what it found.
    b.finish = function(part, d){
      b.render(part, d);
      b.say(part, '');
      b.section(part).find('.ogm-eqa-section-done').text(eqaSummary(part, d));
      b.end(part);
    };
    b.begin = function(part){
      b.running[part] = true;
      b.section(part).addClass('is-running');
      b.section(part).find('.ogm-eqa-section-done').text('');
      b.say(part, EQA_WORKING[part]);
    };
    b.end = function(part){
      delete b.running[part];
      delete b.inflight[part];
      b.section(part).removeClass('is-running');
      if($.isEmptyObject(b.running)){ b.idle(); }
    };
    b.busy = function(){ b.$btn.prop('disabled', true); b.$spin.addClass('is-active'); };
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
      eqaPost({ action: 'ogm_eqa_check_status', nonce: OGM_EQA.check_nonce, post_id: b.postId }).done(function(resp){
        var st = resp && resp.success && resp.data;
        if(!st){ return; }
        b.showBlanks(st.blanks);
        if(b.starting || !$.isEmptyObject(b.running) || st.pending){ return; }
        $.each(['typos', 'notes'], function(i, part){
          if(st[part] && b.section(part).length){ b.render(part, st[part]); b.say(part, ''); }
        });
      });
    };
    b.idle = function(){
      b.$spin.removeClass('is-active');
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

    b.check = function(){
      if(b.$btn.prop('disabled') || b.starting || !$.isEmptyObject(b.running)){ return; }
      var unsaved = eqaEditorDirty();
      b.hadFocus = eqaFocused(b.$btn.get(0));
      b.starting = true;
      b.busy();
      $box.find('.ogm-eqa-section-status').removeClass('is-error').text('');
      b.$status.removeClass('is-error').text(unsaved ? 'Edits since your last save may not be included — Copydesk checks the last saved version. Save first to be sure.' : '');

      eqaPost({ action: 'ogm_eqa_check', nonce: OGM_EQA.check_nonce, post_id: b.postId }).done(function(resp){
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
        $.each(d.parts || {}, function(part, how){
          if(!b.section(part).length){ return; }
          if(how === 'run' || how === 'attach'){
            b.begin(part);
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
        if(j && j.data && j.data.limited){
          b.limit = eqaStamp(j.data);
        } else {
          b.$status.addClass('is-error').text(eqaXhrMessage(xhr) || 'Could not reach the server. Please try again.');
        }
        b.idle();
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

  $('.ogm-eqa-box').each(function(){
    var $box = $(this), b = eqaBox($box);
    $box.data('eqa', b);
    var retry = parseInt(b.$btn.attr('data-retry-in'), 10);
    if(retry > 0){ b.limit = eqaStamp({ limited: true, retry_in: retry, message: b.$limit.text() }); }
    // A part was still running when the page loaded (e.g. a reload mid-check):
    // watch for its result.
    $box.find('.ogm-eqa-section[data-pending="1"]').each(function(){ b.begin($(this).data('part')); });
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
    // The notes section's status line, unless a new check is writing notes.
    function say(msg){ if(b && !b.running.notes){ b.say('notes', msg); } }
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
  $(document).on('change', '.ogm-eqa-model-select', function(){ eqaSyncEffort($(this)); });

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
