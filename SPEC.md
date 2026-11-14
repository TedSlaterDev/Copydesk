# Copydesk — Technical Specification

**Plugin:** Copydesk (formerly Editorial QA / AI Typos — display rename in 1.14.0; **1.15.0 renamed the folder + main file to `copydesk/copydesk.php`** and the Text Domain to `copydesk`. All internal slugs, options, meta keys, admin page slugs (`ogm-editorial-qa*`), and the costs table intentionally keep the `editorial-qa` / `ogm_eqa` identifiers. Because the folder changed, 1.15.0 does NOT upgrade a ≤1.14.x install in place — the old plugin must be deleted first, and its uninstall wipes its data.)
**Author:** Orchard Grove Media, LLC
**Version of record:** 2.6.3
**Requires:** WordPress 6.0+, PHP 8.0+
**Providers:** OpenAI (Responses API) or Anthropic (Messages API) — selectable per site

This document is the specification of record for the plugin's current behavior. It reflects the shipping code in `copydesk.php`, `ogm-eqa-admin.js`, and `ogm-eqa-admin.css`.

**2.6.3 in one line:** a background job OpenAI still hasn't started after 30 seconds is cancelled (a request that never started isn't billed) and sent again as a direct request by the page's next status check, or by the backstop, while the box keeps showing the part as running; typo jobs stop at 3 minutes instead of 15, with advice that fits them; and a job stopped while still queued says OpenAI never started it, with no settings advice (§4.9).

**Why (2.6.3):** on a live site, two checks in one evening sat in OpenAI's queue: both parts of one waited about 2 minutes before OpenAI started on them; on another, the notes never started within the 3-minute cutoff and the typo job was still queued minutes later, under the old 15-minute cutoff, so the box spun on. OpenAI's status page showed no incident. OpenAI's background-mode guide says background requests take longer to start than ordinary ones, and its developer forum has many reports of background requests left queued, where OpenAI staff suggest sending the request again. The same evening's normal runs took OpenAI 2–7 s for typos and 10–26 s for notes, so a direct request sent after 30 s in the queue usually finishes well inside a host's ~40 s limit.

**2.6.2 in one line:** Editor's Notes still running after 3 minutes are stopped — 5 at High, 10 at Extra high, 15 at Max; typo jobs keep 15 — and every OpenAI background request is recorded for the Costs page's **Recent AI requests** table: who started it, how long it waited in OpenAI's queue and how long it took, OpenAI's processing tier, its output and thinking tokens, how it ended, and a fingerprint of what was sent (§4.9, §5b).

**Why (2.6.2):** on a live site, Editor's Notes started from an editor's account (reached through a user-switching plugin) took 5 to more than 15 minutes, while notes for the same post started by an administrator took about 15 seconds, with the same settings and model. The request carries nothing about the user, and the backstop — which runs with no user at all — found the same jobs still running, so the time was spent at OpenAI. OpenAI's own log showed one stalled request had written 9,303 thinking tokens and no answer when the 15-minute cutoff stopped it; a fast one used about 4,300 tokens in all. Why one user's requests stall isn't known. 2.6.2 limits the wait and records what's needed to compare a slow request with a fast one: whether they sent the same thing, whether the time went to the queue or to the work, and which tier OpenAI used.

**2.6.1 in one line:** the fixes from a review of everything since 2.1.1. A typo line whose quoted words could split two ways shows as written, instead of the wrong words as the fix; a save in the block editor no longer closes an open **More suggestions**, and focus inside the box comes back to the same control; a long web address in a note, caption or Check line wraps in the narrow sidebar.

**Why (2.6.1):** before 2.6.0 goes live, one round of a four-lens review (server pipeline, security and privacy, the model's output, the admin box), each finding put to a verifier told to refute it, covered 2.2.0–2.6.0. Of seven findings, two (the same split, found twice) and the fold were confirmed; the wrapping was left plausible by a verifier with no browser and then reproduced in headless Chrome (a 280 px sidebar scrolled sideways), so it is fixed too; three were refuted (§9, "Considered for 2.6.1").

**2.6.0 in one line:** a quieter Copydesk box; what it checks and finds is unchanged. Each section's status pill (**Clean**, **N to fix**, **Error**) sits in its title; a fix reads as the wrong words struck through, an arrow, and the right words in bold, with a **Headline** tag for a fix in the title; a clean check shows only its pill; the "AI can be wrong" reminders are one plain grey line each; a paragraph to add is one flat card with Copy in its top line and the draft set like story text; the "Checks the last saved version" hint sits beside the button; and each check's estimated cost shows only to admins (`manage_options`) (§3.1, §4.7c).

**Why (2.6.0):** after testing 2.5.2 on older posts, the newsroom found every section and kind of content useful, and asked whether the box could be simplified — "spark joy" — though it was already fairly simple. A mockup on real stories showed where the clutter was: a status badge on a line of its own and the same status repeated in words, a numbered list of "BODY: change '…' to '…'" lines, a boxed warning with an icon, a dashed box inside each paragraph card with Copy at its bottom, and a cost line that writers can't act on. On a story with two drafted paragraphs at the classic editor's width, the redesign cut the box from 882 to 629 px tall.

**2.5.2 in one line:** a paragraph to add never goes between what someone said and the quote from them in the next paragraph; it goes after the quote (§4.7f).

**Why (2.5.2):** the staging test of 2.5.1 on four real stories confirmed its fixes — none of eight drafts repeated the paragraph above it, all four listed their paragraphs in story order, and every fact checked was right — but one draft sat between a paragraph reporting what a mother said and her quote in the next one. The exchange rule (2.2.1) covered a back-and-forth, not one speaker. Seven of the eight drafts were background rather than a summing up or what comes next; that is accepted (§9 item 25).

**2.5.1 in one line:** a paragraph to add must tell the reader something the paragraphs around it don't — never restate the one it follows, no empty sentences, and with two or more, not all explanations of a term — and the paragraphs to add are shown in story order, so the writer can paste them top to bottom (§4.7f).

**Why (2.5.1):** the first staging test of 2.5.0 on two real stories confirmed the emoji fix, and the drafts were complete, plain and placed — but of four, one mostly restated the paragraph right above it (2.5.0's prompt said a paragraph "can simply retell the story's own facts more plainly"), one ended on a sentence that said nothing, and three of the four explained a term rather than moving the story along. They also showed in the model's order, so a paragraph for ¶23 came before one for ¶4.

**2.5.0 in one line:** Editor's Notes lead with **paragraphs to paste**. Each check asks for a set number of paragraphs to add (`notes_adds`, 1–3, default 2) and, with drafts on, writes every one of them out in plain words at about a 5th-grade reading level — summing up, explaining or connecting the story's own facts, with a new fact only when the AI is sure of it — ready to paste after the paragraph it names. The smaller notes are no longer drafted and fold under **More suggestions (n)**. And characters outside Unicode's Basic Multilingual Plane (emoji, flags) are now stored as entities and restored on read, so a site whose tables are utf8mb3 no longer loses the notes of every story with an emoji in an embedded post (§4.7d, §4.7e).

**Why (2.5.0):** after a week of staging tests, the newsroom found the notes less helpful than hoped. What it wanted was a couple of sections of text to copy and paste between named paragraphs — fine to publish as is, and editable if the editor likes — not a list of things to research. Filler that moves the story along is welcome; new content only when the AI has it. 2.4's complete-or-nothing rule had made drafts rarer, since a draft that needed any fresh fact wasn't written. The same tests hit a repeatable failure: on about one story in seven (44 of the last 300), every check ended "the server may have cut the request off". Each of those stories had an emoji in an embedded tweet. The site's postmeta table is utf8mb3, which can't hold a 4-byte character, so WordPress refused the notes job — which stores the story's paragraphs — without an error; no job was stored, and the next status check reported the run as cut off. The provider still billed every attempt.

**2.4.0 in one line:** drafts are complete or not written. A paragraph to add or a note's wording no longer leaves `[TK: …]` blanks for facts the AI doesn't have: it is written only when every fact in it is in the story or settled background, so the writer can copy it, adjust it to their voice, and paste it with nothing to fill in. A suggestion that would need new reporting comes without a draft, and code drops any draft that still has a placeholder (`data-no-draft="placeholder"`, §4.7c).

**Why (2.4.0):** reviewing a staging test, the newsroom didn't know what the red bracketed text meant ("The contract review is being conducted by [TK: responsible office or outside reviewer] and covers [TK: contracts and period under review]."), and once it was explained, didn't want it: authors and editors want a sentence or paragraph to copy, tweak and paste, not a form to fill in. Writing the missing facts in would mean the AI inventing them (who is running a review, what a defense said), which is worse than a gap, so a draft that needs them isn't written; the suggestion and its "Check:" line still say what to find.

**2.3.0 in one line:** the typo check now catches a typo that spells another real word — a word one or two letters off from the one the sentence clearly needs ("form the start", "the sate budget") — with a guard against flagging any word that makes sense as written (§4.6). And when a paragraph to add or a note comes back without its draft, the box records which check dropped it, as a code in a `data-no-draft` attribute that writers don't see (§4.7c).

**Why (2.3.0):** on a staging test with a real news story, one run caught "a long holdout" where the story meant "a lone holdout"; later runs, on the same model and on cheaper ones, let it through. The typo check always runs at Low effort (§4.8), so the one catch was luck, not effort. "long" is a real word, so it isn't a misspelling, and the prompt's "when in doubt, leave it out" let the model pass it. That was a gap in the prompt, not the model: with the rule added, three models each caught all 11 mistakes in a planted test story (six of them real-word slips, plus five traps that are correct as written) with no false alarms. The same tests showed paragraphs to add without drafts on some models and drafts on others, and nothing recorded why.

**2.2.3 in one line:** first-person pieces and blank-heavy drafts. For a guest post, column or personal essay, the notes prompt asks for things to ask the author, not background their readers already know, and the fixed drafts block never writes in that author's voice (every wording is left empty). A draft that would be mostly blanks may be one or two sentences, a new "Never pad" rule bans filler, and the draft floor `ADD_MIN_WORDS` drops from 20 to 10 words outside blanks (§4.7c).

**Why (2.2.3):** on a staging test with a first-person guest post by a songwriter, two drafts put sentences in the guest's mouth ("I released [the song] on [TK: release date]…", "I am a … singer-songwriter."), and a paragraph to add explained who a well-known figure was in the middle of a personal tribute. The best suggestion (the headline says the song is rising on the charts, but the body names no chart) came with a draft of four blanks and two sentences of filler ("putting a specific measure behind the response…"). The prompt asked for 60–150 words, and code dropped anything under 20 words outside blanks, so a short, honest draft couldn't survive.

**2.2.2 in one line:** two rules in the notes prompt (tie each paragraph to add to the story's news, with no textbook explainers of a well-known job or institution; don't ask for private medical, family or personal details the story's people haven't shared) and one text-prep change: a line that is only a web address (an embed) is dropped from the typo check and reaches Editor's Notes as `⟦embedded link from host⟧`, so the address is never sent (§4.1 step 11, §4.7c).

**Why (2.2.2):** on the next staging test, one paragraph to add explained in general terms what a well-known office does, which the story's readers already knew and which didn't move the story; two notes overlapped in asking the writer to find out a subject's private medical details. The same post had an embed on a line of its own, and its full address went to the provider as text: it isn't in an attribute, so the link stripping (§4.1 step 3) didn't catch it, and an embed's address is never something the writer typed to be proofread.

**2.2.1 in one line:** sharper drafts — two new rules in the fixed drafts block (be specific: the fact or a `[TK: …]` blank, never a vague phrase; add facts, not caveats about what the story's sources haven't shown) and a placement rule in the notes prompt (never put a paragraph inside a quoted exchange). Prompts only; no code paths changed (§4.7c).

**Why (2.2.1):** on a staging test with a real political story, one draft was mostly caveats ("an investigation alone does not mean charges have been filed", "these are separate questions"), which argues with the story — a rule the prompt already had — and one leaned on "earlier reporting has examined…" instead of a year or a name. It was also placed after the third of five paragraphs of back-and-forth with the subject. The other draft, a plain explainer of the legal process, was what the feature is for.

**2.2.0 in one line:** Editor's Notes now help the writer **grow** the story instead of correcting it: up to two **paragraphs to add**, each placed after the paragraph it belongs with and — with drafts on — written out in full for the writer to edit and paste, then up to five smaller notes under **Additional notes**. Numbers a draft uses that the story doesn't have are highlighted to check, and anything recent or uncertain is a `[TK: …]` blank. The one correction notes used to make — a story that contradicts itself — moved to the typo check as a **conflict** finding (§4.6, §4.7c).

**Why (2.2.0):** the newsroom testing 2.1 didn't want corrections from Editor's Notes. It wanted an easy way to make a story two or three paragraphs longer — what to add, where it goes, and the paragraph itself, with the AI doing the heavy lifting and the writer editing. Corrections already have a home: the typo check, which is short, verbatim-guarded, and read first.

**2.1.0 in one line:** Editor's Notes come back **most important first**, and each note can carry **suggested wording**: a sentence or two in the story's own style that the writer can copy and paste. Any fact the story doesn't already contain is left as a `[TK: …]` blank for the writer to fill in, and the box warns while a blank is left in the saved post (§4.7b).

**2.1.1 in one line:** the notes show in two groups — the top three under **Top Editor's Notes**, up to five more under **Additional notes** — and fixes from a four-lens review of 2.0 and 2.1: only a post's newest check can run each part, stricter wording checks (decimals, entities, invisible characters, more no-comment phrasings and quote marks), a cut-off request shows as an error, screen-reader announcements and focus return, and multisite fixes.

**Why (2.1.0):** on a staging test with a real news story, the most valuable note pointed out that the story gave two different ages for the same person — an error that would have gone live. It showed first only because it was about paragraph 2; 2.0 showed notes in story order. And notes like "Give the vote tally" left the writer to compose the sentence; a fill-in-the-blank sentence saves that step without the AI inventing the tally.

**2.0.0 in one line:** the automatic typo scan is gone. One **Copydesk** box in the post editor has one **Check this post** button, which runs a typo-and-grammar check and Editor's Notes side by side and shows each as soon as it's ready. Each post can be checked a limited number of times per window (default 3 in 20 minutes).

**Why (2.0.0):** results from the automatic scan arrived after the writer had left the post. On a busy news site, 26 of the last 200 published posts went out with typo flags still standing; in 9 of the 10 spot-checked, the flagged text was still live, and 5 of those were real typos. A button puts the result in front of the person who can fix it, while they're still in the post.

---

## 1. Purpose & scope

Copydesk checks a post on request and shows the result in the post editor: **objective typos and clear-cut grammar errors**, and optionally **Editor's Notes** (what the story could add, §4.7). It is an assistant, not an auto-corrector — it never modifies post content.

### In scope (the only things the typo check flags)

| Type (`type` enum) | Examples |
|---|---|
| `spelling` | misspelled words; a name spelled differently from the same name elsewhere in the post |
| `duplicate_word` | "the the", "and and" |
| `broken_capitalization` | "thE", random mid-word caps |
| `broken_punctuation` | "??", "!!", ".." |
| `grammar` (2.0.0) | wrong word forms (its/it's, their/there/they're, then/than, your/you're), a missing or extra small word, subject–verb agreement, a wrong verb form |
| `conflict` (2.2.0) | the text giving the same fact two ways — two ages for one person ("Doe, 52" … "Doe, 54"), or two dates, counts or amounts for the very same thing. Reported as "'Doe, 52' doesn't match 'Doe, 54' — check which is right"; Copydesk doesn't pick one |

### Explicitly out of scope (never flagged)

- Quotation marks and apostrophes — curly or straight (the model is instructed not to mention `"` `'` `“` `”` `‘` `’`).
- Title case / headline style.
- Style and preference: comma choices, passive voice, sentence fragments in news style, who/whom disputes, tone, political/editorial judgment.
- How brands are styled ("Youtube" vs "YouTube") and compound-word choices ("screen shot").
- **Changing a name to a different name** — people, organizations, brands and products get renamed and new ones appear, and the model's knowledge may be out of date (one model "corrected" a network's new name back to its old one). Only clear misspellings of a name are flagged.
- Anything inside a `<blockquote>` — quoted source material is stripped before the typo check (Editor's Notes keeps it, §4.7).

---

## 2. High-level architecture

Single-file plugin (`copydesk.php`) implemented as a static class `OGM_Editorial_QA`, plus two admin assets.

```
 "Check this post" (the Copydesk box, post editor)
        │
        ▼
 ogm_eqa_check (start) ── preflight · what each part does · the limit · count it
        │                    reply: check_id, parts {typos, notes}, box state
        │
        ├──► ogm_eqa_check_typos (check_id) ──► run_typos ──► OpenAI background job
        │                                                       or Claude direct request
        └──► ogm_eqa_check_notes (check_id) ──► run_notes ──► (same)
                 (sent side by side; each section fills in when its part answers)
        │
        ▼
 ogm_eqa_check_status (every 3 s while a part is still running; free)
        │
 ogm_eqa_job_poll (cron backstop: finishes any job the page didn't wait for)
```

Each part is its own PHP request, so with Claude (no background mode) each gets the host's full time limit; with OpenAI each part starts a background job (§4.9) and waits on it briefly.

---

## 3. The check

### 3.1 The Copydesk box

- **Registration:** id `ogm-eqa-metabox`, title **Copydesk**, side, high priority, on each enabled post type (`post_types`). It shows in the classic and block editors to anyone who can edit the post.
- **Layout (`render_meta_box`), top to bottom:**
  1. **Check this post** (primary button), a spinner, and the hint "Checks the last **saved** version." — beside them (2.6.0), or just below when the box is too narrow, as in the block editor's sidebar (before 2.6.0: "…version of the post." on a line of its own).
  2. A status line (`.ogm-eqa-status`, `role="status"`): start errors, and a non-blocking warning when the editor holds unsaved changes (`core/editor` `isEditedPostDirty()`, classic `wp.autosave.server.postChanged()`): "Edits since your last save may not be included — Copydesk checks the last saved version. Save first to be sure." (2.1.1: "may", because an autosave of the writer's own draft writes into the post itself, so the editor can report changes the check does include.)
  3. The **limit line** (`.ogm-eqa-limit`, `role="status"`, `tabindex="-1"`, `hidden` until the limit is reached): "This post was checked 3 times in the last 20 minutes. You can check it again at 4:31 pm." While it shows, the button renders `disabled` with `data-retry-in` (seconds) and turns itself back on at the retry time.
  4. The **blanks line** (2.1.0, `.ogm-eqa-blanks`, `role="status"`, `hidden` at 0): "This post still has a blank to fill in: [TK: vote count]." — the `[TK: …]` blanks left in the saved post (§4.7b). From 2.4.0 drafts never contain one, but writers still type their own, so the line stays.
  5. **Typos & grammar** section (`render_section` → `render_typos_html`). Its title carries the status pill (2.6.0, `typos_badge_html()`, sent as `badge` in the part state): **Error**, **N to fix**, **Clean**, or nothing before the first check.
     - Not checked yet: "Not checked yet."
     - A result: the stale line "The post has changed since this check." when the saved content's hash differs from the checked one, the fixes (`render_report_html()`: a plain `ul.ogm-eqa-fixes`, no numbers), the one-line reminder "AI can be wrong — skip any that aren’t really mistakes.", and a footer "Checked Nov 10, 4:12 pm · est. cost $0.0003" (site timezone; the cost only for users with `manage_options`, 2.6.0 — writers see when it was checked). Each fix goes through `fix_html()` (2.6.0): "BODY: change 'feture' to 'feature'" shows as the wrong words struck through in red, an arrow, and the right words in bold green (screen readers hear "Change feture to feature"), so it doesn't rely on colour alone; a fix in the title is tagged **Headline**; a conflict shows as "Doe, 52, or Doe, 54, — the story says both; check which is right" in amber; a line in any other format (a report stored by an older version) shows as written. A clean result shows only the pill and the footer (before 2.6.0: a Clean badge, then the line "No typos or grammar errors found.").
     - The last check failed: the **Error** pill, the message, and the error time — not the older report, which may be stale. The report stays stored.
  6. **Editor's Notes** section, when notes are on (`render_notes_section`; 2.1.1 titled it "Top Editor's Notes"). A 2.2.0 record (`layout` = `'grow'`, §4.7c): the disclaimer "AI drafts — edit them, and check every fact before you publish.", then up to `ADDS_MAX` (2) **paragraphs to add** — "Add after ¶2" and the opening words of that paragraph, or "Add at the end"; what to add (2.6.0: with a draft, a small caption above it); the drafted paragraph (drafts on), with Copy in the card's top line (2.6.0); "Check: …", where to confirm its facts — then an `h3.ogm-eqa-notes-more` **Additional notes** (styled like a section title) and up to `MORE_NOTES_MAX` (5) smaller notes, each of which can carry suggested wording. With nothing to add, the notes show without that heading. Older records show as they did: a 2.1 record (ranked) shows its top `NOTES_TOP` (3), then Additional notes; notes stored before 2.1.0 (story order) show as one list with "In story order." Or: an error (message + time; the previous notes record is kept but hidden), or the empty text "Paragraphs to paste into this story, written out for you in plain words, plus more suggestions: context, open questions, other perspectives, and sources. Copydesk never changes your post." (2.5.0, §4.7d). Notes have no pill (their `badge` is always `''`); their footer shows the cost only to admins, like the typos one (2.6.0).
- Each section is `<div class="ogm-eqa-section ogm-eqa-section-{part}" data-part>` with an `h3` title (2.6.0: ending in a `span.ogm-eqa-section-badge` slot for the pill, which takes no room while empty), its own `role="status"` line, a visually hidden `p.screen-reader-text.ogm-eqa-section-done` (`role="status"`) that announces what the part found when it finishes (2.1.1, §3.7), and a body. A section whose part is still running renders `data-pending="1"`; the page then polls status at once on load.
- **While a check runs:** the button is disabled; each running section is dimmed (`is-running`) and says what it's doing ("Checking typos and grammar…", "Writing notes… this can take up to a minute."); each fills in when its own part answers, so typos usually appear first; if one part fails, the other still shows.

### 3.2 Start: `ogm_eqa_check`

POST `post_id`. Every box action (`box_request()`) checks nonce `ogm_eqa_check`, the post (404), per-post `edit_post` (403) and an enabled post type (403). There's no broad capability: writers check their own drafts, editors any post they can edit. Nothing is sent to a provider in this step.

1. **Preflight** (`check_preflight`), refused with a message and **not counted**: an API key for the active provider ("Add an OpenAI API key in Copydesk → Settings first."); not password-protected ("Copydesk doesn’t check password-protected posts."); not an auto-draft and not empty ("Save the post first — Copydesk checks the last saved version."); the monthly budget not reached.
2. **Typos part** (`typos_decision`):
   - `attach` when the part's request is in flight (`run_in_flight`: the part's run isn't done and its lock holds that run's check id — a direct request, or the inline wait on a job), whatever job is stored (2.1.1: checked first, so a click during another check's inline wait on a job for older text attaches instead of counting a check whose part would only be refused as locked); or when a typo job for the same content hash and model is running.
   - `reuse` when the stored signature `_ogm_eqa_typos_sig` equals `typos_sig()` of the current text and settings, no error is stored, and a report is stored. Free: the reply carries the stored result.
   - `run` otherwise. A running job for older content or another model is cancelled when the part runs (its usage so far is billed).
3. **Notes part** (`notes_decision`): `off` (notes disabled); `short` (body under `NOTES_MIN_CHARS`, with the message "There isn’t enough here to review yet — save a draft with a few paragraphs first."); `attach` (a notes request is in flight — checked first, as for typos — or a notes job for the same content hash is running); else `run`. Notes are never reused — a second look can differ. A running notes job for older content is cancelled when the part runs.
Before deciding, a run that was cut off is settled (`settle_cut_off_run`, §3.4), so its error — not the older result — decides.
4. **No part is `run`:** reply `{check_id: '', parts, messages, state}`. Free and **not counted** — this is also how an unchanged post with notes off shows its stored result again, even while the limit is reached.
5. **The limit (§3.6):** when reached, HTTP **429** `{limited: true, message, retry_at_gmt, retry_at_local, retry_in}`.
6. **Count the check** (`record_check`): append `{id, t, u, parts}` to `_ogm_eqa_checks` — `id` is 32 hex characters (`random_bytes(16)`), `t` a Unix time, `u` the user ID, `parts` the parts that run. Entries older than max(window, `CHECK_TTL` 600 s) are dropped and at most `CHECKS_KEPT` (20) kept. Reply `{check_id, parts, messages, state}`, where `state` is `box_state()` (§3.4).

Get-then-set, not atomic: two tabs clicked in the same instant on a post at its last allowed check could both pass — at most one extra check. Accepted, like the locks.

### 3.3 Parts: `ogm_eqa_check_typos` / `ogm_eqa_check_notes` (`run_part`)

POST `post_id` and `check_id`. The browser sends both at once, and only for parts marked `run`.

1. **Verify the check** (`check_allows`): `check_id` (`client_check_id()`: 32 lowercase hex, else `''`) must be in this post's `_ogm_eqa_checks`, under `CHECK_TTL` (10 minutes) old, and list this part — and **no newer check may list it** (2.1.1). Otherwise HTTP 409 "This check has expired — click Check this post again." The newest-check rule closes a replay: the run-once record (step 3) remembers one run per part, so two valid check ids sent in turn (A, B, A, B…) each passed because the other had just been recorded — unlimited AI requests for two counted checks. In two tabs, a check started after another tab's start but before its part request leaves that older part refused; the newer one runs.
2. **Lock** transient `ogm_eqa_{part}_lock_{post_id}` with the check id as its value (`acquire_post_lock`). TTL (`part_lock_ttl`): for a background start, max(`request_wall_time(BG_START_OPTS)` + inline wait + 15 s, the direct request's wall time) + 30 s — a refused background start falls back to a direct request in the same click; for a direct request, its `request_wall_time()` + 30 s. Also used for `set_time_limit()`. Held: "This post is already being checked — give it a moment."
3. **Run once:** under the lock, re-read `_ogm_eqa_{typos,notes}_run` (`{id, done}`); if its `id` is this check's, release the lock and reply 409 "This check has already run." Otherwise store `{id: check_id, done: false}`. So each part runs at most once per counted check — calling a part directly can't get around the limit.
4. **Run the part:** `run_typos($post_id, $user_id, $check_id, inline_wait('typos'))` or `run_notes($post, $s, $check_id, inline_wait('notes'))` (10 s by default; §4.9). Whatever ends the run — a stored result, a stored error, attaching to a job that later finishes — marks the run `done` (`mark_run_done`, only for the same id).
5. **Release** the lock (only while it holds this check id) and reply `part_state()`: `{pending, status, badge, html, issues}` for typos (`status` ∈ none | clean | issues | error; `badge`, 2.6.0, the title pill's HTML), `{pending, status, badge, html, count}` for notes (`status` ∈ none | done | error; `badge` always `''`).

### 3.4 Status: `ogm_eqa_check_status`

POST `post_id`. Settles any cut-off run first (2.1.1, `settle_cut_off_run`, also called from `part_state()` and the start): a run that isn't done, whose lock no longer holds its id, with no job meta — the host cut the request off, or PHP died — gets the error "The last check stopped before it finished — the server may have cut the request off. Click Check this post to try again." (`typos_fail` / `notes_fail`, which close the run; for typos the reuse signature is dropped too). Without this the box showed the older report, or "Clean", as the outcome of the check just run. If PHP was in fact still going and finishes, its result replaces the error (`apply_scan_result()` now clears `_ogm_eqa_error`; `finish_notes()` already cleared the notes error). Then it advances each running job once (`advance_scan_job($id, 0)`, `advance_notes_job($id, 0)`: one free retrieval each), schedules the backstop (deduped) if either is still pending, and replies `box_state()`: `{typos: part_state, notes: part_state | null (notes off), pending: bool, limit: limit_state, blanks: {count, message}}` (`blanks` from 2.1.0, §4.7b; also in the start reply's `state`, not in part replies). A part counts as pending when its job meta exists, or its run isn't done and its lock holds that run's id.

### 3.5 Backstop: `ogm_eqa_job_poll($post_id)`

- **When:** a part, a status check or the upgrade leaves a job pending (`schedule_job_poll`): 60 s later, as an Action Scheduler single action (group `ogm_editorial_qa`, args `['post_id' => id]`, deduped) or else a WP-Cron single event (args `[id]`, deduped by `wp_next_scheduled`).
- **What it does** (`job_poll`): advances both job kinds, waiting up to half the cron wait each (`inline_wait('cron')` = 20 s → 10 s each), and reschedules itself while either is pending. The reschedule skips the dedupe, because Action Scheduler counts the running action as scheduled.
- **Why:** every job that's started gets finished and billed in the ledger even if nobody opens the post again, which keeps the budget cap honest. (1.16.0 had no backstop for notes jobs.)

### 3.6 The check limit

- **Settings:** `check_limit` (0–20, default 3; **0 = no limit**) and `check_window` (minutes, 1–1440, default 20). Blank or junk input saves the defaults. Shown as "Allow up to [3] checks per post every [20] minutes."
- **Scope:** per post, shared by everyone who works on it (an editor reviewing ten posts isn't throttled; repeat checks of one post are where cost piles up). Admins aren't exempt. Filter `ogm_eqa_check_limit($limit, $post_id, $user_id)` — return 0 (or less) for no limit, e.g. for chosen users.
- **Counting:** a check counts only when at least one part runs (§3.2 step 4). Refused checks (preflight, limit) never count.
- **`limit_state($post_id, $s, $user_id)`:** the checks whose `t` is inside the window, sorted. Limited when `max > 0 && used >= max`. Retry time = `times[used − max] + window` — when enough checks have aged out to leave room for one more (with the limit just lowered, more than one). `retry_in` = seconds until then (≥ 1). The time shown is rounded **up** to the minute (2.1.1), so "at 4:31 pm" is never before a check is allowed; `retry_at_gmt` and `retry_in` stay exact. Message: "This post was checked {once | N times} in the last {N minutes | minute | hour | N hours}. You can check it again at {g:i a, or M j, g:i a on another day}." (site timezone).
- **The browser:** the 429's message goes in the limit line and the button stays off until `retry_in` has passed, counted from when the reply arrived; then it turns itself back on. A limit in a start or status reply (e.g. this click used the last check, or another tab did) is applied once the check finishes. The server enforces the limit regardless.
- **The monthly budget still applies separately:** site-wide, per UTC month, checked before every request.

### 3.7 The browser (`ogm-eqa-admin.js`)

- One `eqaBox` per `.ogm-eqa-box`. A click (ignored while the button is disabled, a start is open, or a part is running) clears the section messages, shows the unsaved warning if needed, and POSTs the start (30 s timeout). For each part: `run` → mark running and POST the part (210 s timeout, outlasting a direct request); `attach` → mark running and let status checks finish it; `reuse` → show the stored result and "Unchanged since the last check — no new request needed."; `short` / `off` → show the message, if any.
- **A part's reply:** a result → render it in its section (2.6.0: a reply's `badge` string goes in the title's pill slot; a reply without one leaves the pill alone; 2.6.1: a re-render — every block-editor save brings one — keeps an open **More suggestions** open, and focus that was on a control in the old body (counted among its `summary`, `button` and `a[href]`) moves to the same control in the new one; focus elsewhere is left alone) and announce it in the section's `.ogm-eqa-section-done` (2.1.1, `b.finish`): "Typos & grammar: 2 to fix." / "Typos & grammar: clean." / "Typos & grammar: the check didn’t finish.", "Editor’s Notes: 2 paragraphs to add, 5 more notes." / "1 paragraph to add." (2.2.0, from the reply's `adds`) or, with nothing to add, "Editor’s Notes: 5 notes." / "1 note." / "no suggestions." / "Editor’s Notes: the request didn’t finish." — the section body isn't a live region, so before this a screen reader heard "Checking…" and then nothing. The same from a status reply; cleared when the next check starts; `pending` (a background job still running) → "The AI is still checking — the result appears here when it’s ready." (typos) / "The AI is still writing — the notes appear here when they’re ready." (notes), and watch it.
- **Status checks** run every 3 s, up to 200 times (10 minutes), only for parts whose own request has closed — a status reply never "finishes" a part whose request is still open. One status request covers both parts. A failed status check is repeated; one that carries a message (e.g. an expired session) ends the wait with it. After 200: "Still working — reload the page in a minute to see the result."
- **When a part's request fails:**
  - **502** (the host killed PHP — some hosts stop requests at ~40 s with an HTML page and no PHP log): nothing on the server will release the lock, so the page POSTs `ogm_eqa_release_lock` with `kind` and the check id, and that section says "Your server stopped this request after N seconds, before the AI finished. Many hosts cap how long a request may run — a lower Effort or a faster model in Copydesk → Settings finishes sooner." (typos: "a faster model" only — Effort doesn't apply to typos). The check still counts; the provider may already have billed for it.
  - **Timeout, or HTTP 0 / 503 / 504 / 524** (a proxy gave up; PHP may still be running): "Still working on the server — this updates when it finishes." and status checks take over.
  - **A JSON error** (409 expired / already run, 403, `-1` expired nonce → "Your session expired. Reload the page and try again.") is shown in that section; anything else: "Could not reach the server. Please try again."
- **The start request fails:** the message goes in the status line and nothing is counted.
- **Focus (2.1.1):** the button is disabled while a check runs, and a focused button that's disabled hands focus to `<body>`. So a click records whether the button had focus; when the check ends, if focus is still on `<body>` (the writer hasn't moved on), it goes back to the button — or, while the limit keeps it off, to the limit line (`tabindex="-1"`). The limit and blanks lines are live regions and are written only when their text changes, so re-applying the same message isn't announced again.
- **The blanks line (2.1.0):** shown or hidden from `state.blanks` in start replies and from `blanks` in status replies (`b.showBlanks`); a reply without it leaves the line alone. In the block editor the page also watches saves (`eqaWatchSaves`: `wp.data.subscribe`, `core/editor` `isSavingPost()` going from true to false, autosaves excluded) and after each one sends a status request (`b.afterSave`) — free, no AI request — so the line updates without a reload. From 2.1.1 the same reply also re-renders both sections, and clears their status lines, unless a check started meanwhile (tested when the reply arrives) or a part is pending — so "The post has changed since this check." appears after a save, as it does in the classic editor, which reloads on save.
- **Copy (2.1.0):** a delegated click handler on `.ogm-eqa-copy` copies the `textContent` of the `.ogm-eqa-note-wording-text` in the button's note (`.ogm-eqa-note`; 2.6.0, since a draft's Copy sits in the card's top line, outside the wording) — plain text, `[TK: …]` blanks included, so they stay visible in the post until filled. In order: `navigator.clipboard.writeText()` (needs a secure context: HTTPS or localhost); if it's missing or rejects, an off-screen read-only `<textarea>` + `document.execCommand('copy')` (covers plain-HTTP dev sites); if both fail, the wording is selected and the notes status line says "Press Ctrl+C (⌘C on a Mac) to copy." (2.1.1: focus taken by the textarea goes back to where it was, e.g. the Copy button; Chromium still copies the page selection with focus on a button.) After a copy, focus returns to the button, which reads "Copied" (its `aria-label` too) for 2 s — a second copy restarts the timer — and the notes status line says "Copied. Fill in the [TK: …] blanks before you publish." (or "Copied." when there are none). While a new check is writing notes, the status line is left alone. **Drafts (2.2.0):** a drafted paragraph's Copy button carries the exact text in `data-copy` (escaped as plain text), paragraph break included, and that is what's copied — two paragraphs go to the clipboard as two, separated by a blank line, which the block editor pastes as two paragraph blocks; other wording copies the shown text. Its label is "Copy suggested paragraph" or "Copy suggested paragraphs", kept (`data('eqa-label')`) and restored after "Copied". A draft without blanks gets "Copied. Edit it and check every fact before you publish."

---

## 4. Processing pipeline

### 4.1 Text preparation (`prepare_text_for_scan`)

1. Preserve classic-editor `[caption]` **text** (the inner markup is removed by later passes) — then `strip_shortcodes()` on the body.
2. Remove HTML comments (`<!-- … -->`) — editor notes and block-editor delimiters (`<!-- wp:… -->`) are never proofreadable content.
3. Remove URL/tracking attribute values (`href`, `src`, `srcset`, `data-*`) so they aren't transmitted even when `strip_html` is off (scoped to tag interiors — prose like "set src = 42" is untouched).
4. Remove all `<blockquote>…</blockquote>` content — innermost-first loop, so **nested** quotes can't leak; each removal substitutes a newline boundary.
5. Remove `<script>`/`<style>` blocks **with their contents** — always, even when `strip_html` is off (embed code is never proofreadable text).
6. Convert block-level boundaries (`<br …>`, `</p>`, `</div>`, `</h1–6>`, `</li>`, `</td>`, `</th>`, `</dt>`, `</dd>`, `</caption>`, …) to newlines, so paragraphs, headings, and **table cells** stay on separate lines.
7. Optionally `wp_strip_all_tags($content, false)` (the `strip_html` setting; on by default). The `false` **keeps line breaks** — collapsing them (the old `true`) glued e.g. a "WATCH:" heading to the next paragraph and produced false mid-sentence capitalization flags.
8. `html_entity_decode()` (ENT_QUOTES | ENT_HTML5) on title and body.
9. Unicode NFC normalization (`normalizer_normalize`) when `intl` is available.
10. Strip invisible characters: soft hyphen `U+00AD` (recreated by `&shy;` decode), `U+200B–200F` (zero-widths + LRM/RLM), `U+2060` word joiner, `U+FEFF` BOM.
11. **A line that is only a web address** (2.2.2: `https?://` with no spaces, alone on its line apart from spaces, tabs, NBSP, narrow NBSP and a trailing `\r`) is an embed — WordPress turns it into a video, post or tweet card — not text. The typo check drops it; Editor's Notes get `⟦embedded link from {host}⟧` (host lowercased, a leading `www.` removed; `⟦embedded link⟧` if it has none), so the notes still know the story embeds something from that site and treat it as already linked. Either way the address is never sent. An address inside a sentence is left as text.
12. Collapse runs of spaces/tabs/NBSP/narrow-NBSP to a single space; collapse 3+ newlines to 2; trim.
13. **Cap the BODY** at `apply_filters('ogm_eqa_max_input_chars', 20000)` chars (0 disables), trimming back to a **word boundary** so the cut can't fabricate a half-word "misspelling"; the title is never capped.
14. Emit a single payload string: `"TITLE:\n{title}\n\nBODY:\n{body}\n"`.

Password-protected posts (`post_password` set) are **never checked** — the start request refuses them (§3.2) before any text is prepared, and `run_typos` / the notes request check again.

**Today's date (2.0.0):** the typo request's input is `typo_input()` = "Today's date: {F j, Y}" (`wp_date`, site timezone) + a blank line + the prepared payload, so a recent date or a just-announced event isn't "corrected". The line is added at request time: it isn't part of the prepared text, so it doesn't change the content hash, the reuse signature or the haystack the guards check against (§4.5), and `prep_test`'s baseline stays byte-identical. (Editor's Notes has always sent the date.)

### 4.2 Reuse (`typos_sig`)

The prepared text's `hash('sha256', …)` is stored as `_ogm_eqa_scanned_hash` with each result (it drives the "changed since this check" line). A 2.0.0 result also stores `_ogm_eqa_typos_sig` = SHA-256 of `hash | provider | model | resolved typo effort | clamped max output tokens | SHA-256(typo_instructions())`. A check whose signature matches, with a report stored and no error, **reuses** the stored result for free (§3.2). Anything that could change the answer — the text, title, provider, model, max output tokens, the prompt, or Strip HTML changing what's sent — runs the check again. The Effort setting doesn't, since it applies to notes only. Results from 1.x carry no signature, so a post's first 2.0 check always runs. 2.1.0 adds a line to the default typo prompt (§4.6), so on a site using the default prompt each unchanged post's first check after upgrading runs once instead of reusing.

2.2.2's embed rule (§4.1 step 11) changes the prepared text only of a post with a line that is only a web address: such a post shows "changed since this check" once after upgrading and its next check runs instead of reusing. Every other post's prepared text is byte-identical (`prep_test`).

A check the token budget cut off (`ogm_eqa_truncated`) is billed and stores the error with no signature, so the next click runs again. (1.16.0's `_ogm_eqa_truncated_sig`, which stopped *automatic* re-scans of a post that kept running out of room, is no longer written; uninstall still deletes it.) The truncation error names the fix (`scan_truncated_message()`): with a thinking allowance (`thinking_allowance(effort) > 0`) "Try again, or choose a different model"; otherwise raise Max output tokens.

### 4.2b Provider dispatch (`run_typos`)

`run_typos($post_id, $user_id, $check_id, $wait)` re-checks the preflight (key, password, budget; `typos_fail()` stores the error and closes the run), prepares the text, resolves the provider, key, model and typo effort, then for OpenAI starts a background job (§4.9) or, for Anthropic (or OpenAI with background mode off or refused), calls `call_anthropic_for_typos()` / `call_openai_for_typos()` directly. Every path ends in `apply_scan_result()`, which records the cost, stores the report (or the error), the hash, the model, the user (`_ogm_eqa_last_trigger_user_id`, now "who checked") and the signature, and marks the run done. Both providers build the report through the shared `build_report_from_issues()`, so the output is identical regardless of provider.

### 4.3 OpenAI request (`call_openai_for_typos`)

- **Endpoint:** `POST https://api.openai.com/v1/responses`
- **Auth:** `Authorization: Bearer <api_key>`
- **Timeout:** by the typo effort (§4.8) — always Auto, so 45 s × 3 attempts — via `wp_remote_post`.
- **Body:**
  - `model` — from settings (default `RECOMMENDED_MODELS['openai']` = `gpt-6-luna`; empty falls back to it).
  - `instructions` — the short system prompt enumerating in-scope/out-of-scope rules.
  - `input` — `typo_input()`: today's date line + the prepared TITLE/BODY payload (§4.1).
  - `max_output_tokens` — `max(300, min(2000, setting)) + thinking_allowance(effort)` (§4.8).
  - `reasoning.effort` (reasoning models) **or** `temperature: 0` (sampling models) — `apply_openai_effort()`, §4.8.
  - `text.format` — strict JSON-schema structured output:

```jsonc
{
  "type": "json_schema",
  "name": "typo_report",
  "strict": true,
  "schema": {
    "type": "object",
    "additionalProperties": false,
    "required": ["issues"],
    "properties": {
      "issues": {
        "type": "array",
        "items": {
          "type": "object",
          "additionalProperties": false,
          "required": ["location", "type", "quote", "bad", "good"],
          "properties": {
            "location": { "type": "string", "enum": ["TITLE", "BODY"] },
            "type":     { "type": "string",
                          "enum": ["spelling", "duplicate_word",
                                   "broken_capitalization", "broken_punctuation",
                                   "grammar"] },
            "bad":      { "type": "string", "maxLength": 80 },
            "good":     { "type": "string", "maxLength": 80 }
          }
        }
      }
    }
  }
}
```

Both providers' HTTP POSTs go through `request_json()`, which retries with a 1s→2s backoff on transient statuses (`429, 500, 502, 503, 529`) and, at effort Medium or lower — always the case for a typo check — on transport errors (3 attempts) (`effort_request_options()`). Other statuses return immediately for the caller to handle.

`bad` and `good` are verbatim spans (≤ 80 characters), so a missing word reads as `bad` "went the store" → `good` "went to the store".

### 4.3b Anthropic request (`call_anthropic_for_typos`)

- **Endpoint:** `POST https://api.anthropic.com/v1/messages`
- **Auth:** `x-api-key: <api_key>` + `anthropic-version: 2023-06-01`.
- **Timeout:** by the typo effort, as for OpenAI.
- **Body:**
  - `model` — from settings (default `RECOMMENDED_MODELS['anthropic']` = `claude-haiku-5-5`; empty falls back to it).
  - `system` — the same shared system prompt (`typo_instructions()`).
  - `messages` — a single user turn carrying `typo_input()` (date line + TITLE/BODY payload).
  - `max_tokens` — `max(300, min(2000, setting)) + thinking_allowance(effort)`.
  - `output_config.effort` where the model supports effort, (typo checks are always Auto, so never an explicit level and never `thinking` on models that only think when asked) — `apply_anthropic_effort()`, §4.8. Never `temperature` (Claude 4.7+ / 5.x reject non-default sampling parameters).
  - `output_config.format` — a `json_schema` structured output with the **same** `issues[]` shape as OpenAI, **minus the `maxLength` constraints** (an unsupported keyword the official SDKs strip client-side; the plugin uses raw HTTP so it omits them). No `strict` / `name` keys — Anthropic's format doesn't take them. GA on Haiku 4.5 / Sonnet 4.6 / Opus 4.8, so no beta header.

### 4.4 Response handling

**OpenAI:**
- Non-JSON body → `WP_Error`; HTTP ≥ 300 → `WP_Error` carrying `error.message`.
- The structured payload is extracted defensively via `extract_structured_payload_fallback`, which handles several Responses API shapes: `output_json.json`, `output_json.data`, `output_text` containing JSON, top-level `output_text`, and a message-walk fallback.

**Anthropic:**
- Non-JSON body / HTTP ≥ 300 → `WP_Error`; `stop_reason: "refusal"` → `WP_Error`.
- The payload is the first `text` content block, JSON-decoded.

Either provider: missing/!array `issues` → `WP_Error` with a short snippet (full response is **not** stored, for privacy).

### 4.5 Report construction

The human-readable report is built **server-side from validated issues only** by the shared `build_report_from_issues()` (the model cannot inject commentary). For each issue with non-empty, differing `bad`/`good` and a valid `location`:

```
N. LOCATION: change 'bad' to 'good'
```

A **conflict** (2.2.0, §4.6) reads `N. LOCATION: 'bad' doesn't match 'good' — check which is right`. Both versions must be in the scanned text (the verbatim guard below checks `good` as well as `bad`), a pair whose sides normalize equal is dropped, and the pair is deduplicated either way round and wherever it was found (key `conflict|` + the sorted pair). The location is where `bad` was found.

Issues are additionally dropped by `is_unwanted_case_change()` when the change is **case-only** and lowercases a **word-initial** capital (proper nouns, acronyms, headings, sentence/line starts) — the scanner can't distinguish those from real errors. Mid-word case fixes (`thE`→`the`) and capitalizing a word (`paris`→`Paris`) are unaffected. The prompt also instructs the model not to produce these.

Further server-side guards (1.11.0–1.12.0):

- **Dedup** — findings are keyed on `location + norm(bad) + norm(good)`; repeats of the same finding are listed once.
- **Verbatim-presence (hallucination) guard** — `build_report_from_issues($issues, $haystack)` receives the exact scanned text from both providers; any finding whose `bad` doesn't occur in it is dropped. `norm()` is case-, whitespace-, and quote-style-insensitive (curly quotes/apostrophes → straight, en/em dashes → hyphen), so provider quote-style drift can't drop real findings. An empty `$haystack` disables the guard (back-compat).
- **Per-segment location check (1.12.0)** — the haystack is split on the `TITLE:/BODY:` frame; a finding present only in the other segment is **relabeled** rather than dropped; present in neither → dropped.
- **ALL-CAPS guard (1.12.0)** — `is_unwanted_case_change()` also rejects any case-only "fix" of a fully-uppercase word (`HUGE`→`Huge`).

**Request tuning:** see §4.8 (1.16.0 replaced the 1.12.0 rule "`^o\d` / `gpt-5*` → effort low, else temperature 0", which missed GPT-6 and left Claude untuned).

**Truncation detection (1.12.0):** OpenAI `status: incomplete` (reason `max_output_tokens`) and Anthropic `stop_reason: max_tokens` return a dedicated actionable error pointing at the Max output tokens setting instead of a generic parse failure. Provider `usage` is attached as `WP_Error` data, and the typo check records it in the cost ledger so failed checks still count toward the monthly budget cap. Default `max_output_tokens` is now 1000 (existing installs keep their saved value).

If no actionable issues remain, the report is the literal `"No typos or grammar errors found."` (`NO_TYPOS`, 2.0.0; 1.x stored `"No obvious typos detected."`). `is_clean_report()` accepts both, exact match only. Issue count is derived by `count_numbered_issues` (counts lines matching `^\d+[.)]\s`); a clean report forces count `0`.

### 4.6 Typo & grammar instructions (system prompt)

`default_typo_instructions()` is the built-in prompt (public, shown/edited in Settings → Advanced as "Typo & grammar instructions"). 2.0.0 widens its scope to **clear grammar errors (type "grammar")** — its/it's and the other wrong word forms, a missing or extra small word, subject–verb agreement, a wrong verb form — and adds explicit exclusions: style and preference, brand styling and compound-word choices, and the **names rule**: never change a name to a different name (people, organizations, brands and products get renamed, and "your knowledge may be out of date"); flag only clear misspellings, such as swapped, missing or doubled letters, or a spelling that differs from the same name elsewhere in the post. The 1.x blanket "word choice is out of scope" line is gone (its/it's is a word choice). 2.1.0 adds: "Text in the form [TK: …] is a placeholder the writer hasn't filled in yet. Never flag it." — the box warns about blanks itself (§4.7b).

`typo_instructions()` returns the admin's `custom_instructions` setting when it is a real customization, else the default. Sanitization collapses saved text identical to the (sanitized) default back to `''` so default improvements ship with plugin updates until the admin actually customizes — a site on the default gets the grammar scope automatically; a customized prompt is used as written. A **Reset to default** button refills the textarea client-side from a localized copy (`OGM_EQA.default_instructions`); the JSON schema is enforced independently of this prompt, so edits cannot break the report format.
**Line endings (1.16.0):** browsers submit textarea values with CRLF line breaks, so before 1.16.0 every Settings save stored the default prompt as a CRLF copy that never matched — freezing the site on that copy. `normalize_prompt()` now converts CRLF/CR to `\n` before sanitizing and comparing (both prompts), and `custom_prompt($stored, $default)` treats a stored value equal to the normalized default as `''` on **read** (in `typo_instructions()`, `notes_instructions()`, and the Settings badges), so sites frozen by the old bug follow the default again without a re-save. **Past defaults (2.1.1):** a site that last saved Settings before 1.16 stored the default of its day — with CRLF — so it never matched the current default and stayed frozen on that copy. `custom_prompt()` also treats as `''` a stored typo prompt whose SHA-256 is in `PAST_DEFAULT_PROMPTS` (the 1.12–1.16 default and the 2.0.0 default, each hashed after normalizing), so those sites follow the current default too. A prompt the admin actually edited never matches a past default's hash.

**Conflict (2.2.0):** the prompt adds a kind of finding — the text contradicting itself (type `conflict`, added to both providers' schema enums): "the same fact given two different ways — two ages for one person, or two dates, counts, or amounts for the very same thing", one version in `bad` and the other in `good`, both copied verbatim ("Doe, 52" and "Doe, 54"); only a clear contradiction about the same thing, and a name spelled two ways stays a spelling finding. The numbers rule gains "(A conflict changes nothing: it only points out the two versions.)" and the verbatim rule covers a conflict's `good`. 2.1's Editor's Notes caught contradictions as Verify notes; from 2.2.0 notes never correct (§4.7c), so the check moved here, where findings are short, verbatim-guarded and read first. The prompt change changes the reuse signature (§4.2). `PAST_DEFAULT_PROMPTS` adds the 2.1 typo default and two notes defaults (1.16–2.0, and 2.1); `custom_prompt()` checks the one list for both prompts, so a site that saved Settings on any of them follows the current defaults. 2.2.1 adds 2.2.0's notes default; 2.2.2 adds 2.2.1's; 2.2.3 adds 2.2.2's.

**Real-word slips (2.3.0):** a one- or two-letter typo that spells another real word ("lone" typed as "long") isn't a misspelling, and the prompt's "when in doubt, leave it out" let it through. The prompt adds, after the grammar line and before the conflict line: "A typo that spells another real word (type "spelling"): a word one or two letters off from the word the sentence clearly needs, especially when the text uses the right phrase elsewhere ("the sate budget" where the text elsewhere says "the state budget") or the sentence makes no sense as written ("form the start", "an untied front"). Never flag a word that makes sense as written." The examples are made up for the rule; none comes from a story it was tested on. No schema change: these are `spelling` findings, and the verbatim guard (§4.5) applies as before. `PAST_DEFAULT_PROMPTS` adds the 2.2.x typo default (`tests/fixtures/typo-prompt-2.2.txt`), so a site that saved Settings on it gets the rule. The prompt change changes the reuse signature (§4.2): on a site using the default, each post's next check runs the typo check once instead of reusing its stored result.

### 4.7 Editor's Notes

On/off (`notes_enabled`, "Include Editor’s Notes": on for new installs; an upgraded site keeps its choice, and one that never chose stays off, §11). When on, every check runs notes as its second part (§3.3), side by side with the typo check — never from cron except to finish a started job (§3.5), and never touching typo meta.

- **Surface:** the Editor's Notes section of the Copydesk box (§3.1). 1.16.0's separate `ogm-eqa-notes` box, its button and its `ogm_eqa_editor_notes` / `ogm_eqa_notes_status` actions are gone.
- **Material (`notes_material`):** `clean_title()` + `clean_body($content, true, $for_notes = true)` — the same cleanup as the scan (`clean_body` is shared and byte-identical for the scan; `tests/unit/prep_test.php` guards that) except quoted passages are **kept**, on their own lines, and the text of every `<a href>` is wrapped as `⟦text⟧` before attribute values are stripped (the URL is never sent; empty markers from linked images are removed). 2.2.2: a line that is only a web address becomes `⟦embedded link from {host}⟧` (§4.1 step 11). The input header and the default prompt tell the model marked text is already linked; excerpts strip the markers. Split on newlines into paragraphs; `hash` = SHA-256 of title + paragraphs (drives the stale warning). Bodies under `NOTES_MIN_CHARS` (200) are refused before any request.
- **Request (`call_structured`):** one structured-output call to the active provider/model — OpenAI Responses (`text.format` json_schema strict, name `editor_notes`) or Anthropic Messages (`output_config.format`), tuned by the same `apply_openai_effort()` / `apply_anthropic_effort()` as the scan (§4.8). Input: today's date, headline, `[n]`-numbered paragraphs (the header line explains the `⟦ ⟧` link markers, so it holds with a custom prompt too). Token cap `NOTES_MAX_TOKENS` (4000) + `thinking_allowance(effort)`. Options via filter `ogm_eqa_notes_request_options` (defaults: `effort` = the resolved level — Auto → `medium`, `explicit`, temperature 0.3 for sampling models, timeout 90 s → 120 s at High → 170 s at Extra high/Max, 2 attempts, **no transport retry**, and `retry_within` 15 s: a 429/5xx is retried only when it came back within 15 s — a writer is waiting). Worst case = 15 + 1 + timeout (186 s at Max), inside the JS's 210 s wait. That's the direct path (Anthropic, or OpenAI after a background refusal), and the notes part's lock (§3.3) is sized from it; OpenAI normally runs as a background job (§4.9). The stored record includes `effort`. Truncation, refusals, incomplete and unparseable replies return `WP_Error`s that carry token usage.
- **Schema (`notes_schema($with_wording)`, 2.2.0):** two lists, both required: `add: [{paragraph: int, add, check}]` first (so the model writes the paragraphs first), then `notes: [{type ∈ context|question|perspective|source, paragraph: int, note, why}]` (`NOTE_TYPES_ASKED`: Verify is no longer offered; `NOTE_TYPES` keeps it so older records still show). All fields required, `additionalProperties: false`, no length/range/count keywords (Anthropic rejects them). With drafts on (§4.7c) each item in both lists also has a required `wording` string (OpenAI strict mode needs every property required; `''` = none) — from 2.5.0, the paragraphs to add only (§4.7d). 2.1's schema was the `notes` list alone, with `verify`.
- **Validation (`build_notes($raw, $paragraphs, $wording, $title, $grow)`):** tags stripped, whitespace collapsed (`clip_text()`), `note` ≤ 300 / `why` ≤ 240 chars at a word boundary, near-duplicates dropped, unknown type → `context`, paragraph outside 1..n → 0 ("Whole story"). **2.1.0:** the model's order is kept — it decides both what survives the cap and the order shown (2.0 re-sorted into story order). Each note gets an 8-word `excerpt` of its paragraph, and `wording` checked by `clean_wording()` (§4.7b; `''` when wording is off). **2.2.0** (`$grow`, a request 2.2 started): Verify notes are dropped, at most `MORE_NOTES_MAX` (5) are kept, wording is checked as kind `'note'`, and each note gets `flags` (§4.7c). Without `$grow` — a job 2.1 started and 2.2 finished — 2.1's rules hold: Verify kept, up to `NOTES_MAX` (8), the strict number check. The paragraphs to add are validated by `build_adds()` (§4.7c).
- **Guards (`generate_editor_notes`):** API key present, not password-protected, long enough, monthly budget not reached — all checked before any request.
- **Ledger:** every billed request (success or billed failure) is recorded with `kind = 'notes'`.
- **The part (`run_notes`):** `notes_request()` runs the guards and builds the request (a failure is stored via `notes_fail()`). With OpenAI: a running job for the same content hash is attached to; a job for older content is claimed and cancelled (its usage billed as `notes`); then a background job starts (`start_notes_job`) and is advanced with the click wait, scheduling the backstop if still pending. A refused background start (`ogm_eqa_no_background`) falls back to the direct request in the same click. The finisher (`finish_notes`) records the cost, stores the record (or the error) and marks the run done.
- **Errors:** a failed notes request stores `_ogm_eqa_notes_error` = `{message, gmt}` (sanitized). The section shows the error instead of the notes; the previous `_ogm_eqa_notes` record is kept and shows again after the next successful check, which clears the error.
- **Prompt:** `default_notes_instructions()` (rewritten in 2.2.0, §4.7c) / `notes_instructions($wording)` with the same `''`-means-default rule, CRLF handling and past defaults as §4.6; Reset button uses `OGM_EQA.default_notes_instructions` (localized on Copydesk pages only). With wording on, the fixed wording block is appended after the default or custom prompt (§4.7b). 2.5.0: `notes_instructions($wording, $adds)` always appends the fixed count line (`adds_instruction()`, §4.7d) after the prompt, before the drafts block.

### 4.7b Ranking and suggested wording (2.1.0)

**Most important first.** 2.1's default notes prompt defined the order (2.2.0 replaced it with two lists, each most useful first, §4.7c):

```
The draft arrives as numbered paragraphs, like [3]. Return up to 8 notes, most important first:
1. Anything that would be an error if the story published as is: the story contradicting itself (two different ages for one person, figures that don't add up) or a claim its own text doesn't support.
2. Questions most readers will ask that the story doesn't answer.
3. A missing response, reaction, or affected party.
4. Sources to cite and helpful background.
Within each level, put what matters most to readers first. Each note has:
```

Sites on the default prompt get it automatically; a customized prompt is used as written, and the model's own order is kept either way. Each note keeps its location label ("¶6 · “Mayor Pro Tem…”" or "Whole story"), so the writer can still find the spot. New records store `order` = `'rank'`. **Display groups (2.1.1, from a staging test):** a ranked 2.1 record shows its first `NOTES_TOP` (3) notes under the section's own title (**Top Editor's Notes** in 2.1.1, **Editor's Notes** from 2.2.0), and any others — at most 5, as `NOTES_MAX` is 8 — under an `h3.ogm-eqa-section-title.ogm-eqa-notes-more` **Additional notes** (a hairline above it; no heading at 3 or fewer). 2.1.0's "Most important first." line is gone: the headings say it. A record from before 2.1.0 (story order, no `order` key) shows as one list with "In story order." (`.ogm-eqa-notes-order`) when it has two or more notes, so its order isn't read as a ranking.

**The setting:** `notes_wording` (0/1, **default 1** for new and existing installs; does nothing while notes are off). Settings → Copydesk box, under "Include Editor’s Notes": "Draft the paragraphs for writers to paste" (2.2.0; 2.1 said "Suggest wording writers can paste"), with the help text (2.4.0) "Writes each suggested paragraph in full, in the story’s style, and a sentence or two for smaller notes, ready for the writer to copy, adjust and paste. A draft is written only when the AI can write all of it from the story and settled background — nothing to fill in; a suggestion that needs new reporting comes without one. Numbers that aren’t in the story are highlighted to check." (2.1–2.3 said anything recent or uncertain is left as a [TK: …] blank.) The request carries the flag (`notes_request()['wording']`, kept in the job context with the title for a background job); new records store `wording` = 1/0, meaning whether wording was requested.

**The wording block** (`wording_instructions()`), appended to the notes system prompt when the setting is on. It isn't editable, so its safety rules hold with a custom notes prompt too. 2.1's block (2.2.0's drafts block is in §4.7c):

```
Suggested wording. Each note also has:
- wording: one or two sentences, under 50 words in all, that the writer could paste into the story to make this addition, written to fit after the paragraph the note names. Leave it empty ("") for verify and source notes, and whenever a useful sentence can't be written.

Rules for wording:
- Use only facts already in the story. Write every other fact (a number, name, date, place, title, or outcome) as a blank in the form [TK: what's needed], such as [TK: vote count] or [TK: date of the special election]. Use at most three blanks; if it would need more, leave wording empty.
- Never write a quotation or put words in anyone's mouth. Never say that anyone was contacted, declined to comment, or didn't respond.
- Write it so it reads as if the writer wrote it: match the story's tense, how it names people (full name first, then the form the story uses), how it attributes ("said" or "says"), and its usual sentence length.
- Match the style, not the slant: state facts plainly, with no opinion, commentary, or loaded adjectives, even where the story uses them.
```

`TK` is the newsroom mark for "to come": self-explanatory with its label, never in a finished story, and easy to find again. Plain `[vote count]` brackets would collide with editorial brackets inside real quotes ("He [the mayor] said…"). Voice is handled entirely by the prompt; Copydesk still never edits the post — the writer chooses whether to paste.

**Validation (`clean_wording($w, $story_numbers, $kind)`).** Nothing the model writes is shown unchecked. The rules below are 2.1's (kind `''`); 2.2.0's kinds change the limits and the number rule (§4.7c). Wording is `''` for `verify` and `source` notes (`WORDING_NO_TYPES`: tasks, not text). Otherwise it is first reduced to plain text (`plain_wording()`, 2.1.1): tags stripped and HTML entities decoded, repeated until nothing changes (at most 4 passes, so `&amp;quot;` can't hide a quote mark), Unicode NFC, soft hyphens, zero-width and bidi-control characters removed, and every kind of space (non-breaking, thin, ideographic…) folded to one space. The checks run on that text, and **it is what's stored, shown and copied** — so what the writer sees is exactly what was checked. Then it is dropped — set to `''`, never cut or repaired, and **the note itself is kept** — when:

1. it isn't a string, is empty, or is over `WORDING_MAX_CHARS` (400) characters;
2. it has more than `WORDING_MAX_BLANKS` (3) blanks, or a square bracket outside a well-formed blank. A blank is `BLANK_RE` = `/\[\s*TK\s*:\s*([^\[\]\s][^\[\]]{0,59}?)\s*\]/iu` (a label of 1–60 characters, not blank), normalized to `[TK: label]`;
3. it doesn't end with `.`, `?` or `!` (a truncated reply), or has fewer than 4 words outside blanks;
4. it contains a double quotation mark: `"`, `“`, `”`, `„`, `‟`, `«`, `»`, `＂`, `〝` or `〞` (single quotes can't be told from apostrophes, so they aren't checked);
5. it matches `CONTACT_RE` — backing up the prompt's rule: "for comment"; "declined/refused to comment/respond/answer/discuss/elaborate/say"; "declined comment"; "no comment"; "reached out"; did/does/has/have/had/could/would + not (or n't, straight or curly) + optional "immediately"/"yet"/"publicly" + respond(ed)/return(ed)/repl(y/ied)/answer(ed)/comment(ed)/be reached; "yet to respond/comment/reply/return/answer"; was/were/is/are + not + optional "immediately" + available/reachable for/to comment; and calls/messages/emails/texts/voicemails/inquiries/requests … "went unanswered" or "were not (immediately) returned/answered" (2.1.1 added the tenses, "yet to", "not available for comment" and the unanswered-calls forms);
6. **the number check:** a number outside blanks that isn't in the story. Commas inside numbers are removed on both sides (`digits_normalized`), so `$4,000` matches `4000`; the story's numbers (`story_numbers`) come from the title and paragraphs. A number is `NUMBER_RE` = `/\d+(?:\.\d+)*/u` (2.1.1), so a decimal must appear whole: "5.4" passes only if the story has "5.4" — before, the wording's 5 and 4 were matched separately and passed in any story with a 5 and a 4. Version-style numbers ("2.1.1") are one number too. (Kind `''` only: from 2.2.0 such a number is kept and highlighted, §4.7c.)

**Display** (`render_notes_html`), inside the note card after the "why" line:

```html
<div class="ogm-eqa-note-wording">
  <span class="ogm-eqa-note-wording-label">Suggested wording</span>
  <p class="ogm-eqa-note-wording-text">The council voted <mark class="ogm-eqa-blank">[TK: vote count]</mark> to …</p>
  <button type="button" class="button button-small ogm-eqa-copy" aria-label="Copy suggested wording">Copy</button>
</div>
```

The text is escaped first (`htmlspecialchars(…, ENT_QUOTES, 'UTF-8', true)` — double-encoding on, unlike `esc_html()`, so an entity stored in a pre-2.1.1 record shows as typed rather than turning into the character it names) and blanks are wrapped in `<mark>` afterwards, so a label containing `<` or `&` stays inert. Blanks are red and bold, and their visible `[TK: …]` text marks them too, so they don't rely on color alone. Copy: §3.7.

**Leftover blanks** (`unfilled_blanks($post_id)` → `blanks_state()`): the distinct blanks in the **saved** title and content — `[TK: …]` or a bare `[TK]`, any case (`LEFTOVER_BLANK_RE`), after stripping tags and decoding entities — in the order found, the first spelling kept. No request is sent, nothing is stored, and it doesn't depend on notes being on. `box_state()['blanks']` = `{count, message}`: one → "This post still has a blank to fill in: [TK: vote count]."; several → "This post still has 3 blanks to fill in: [TK: a], [TK: b], [TK: c]." listing the first three, then "and N more". It's rendered with the box and updated from start and status replies and after block-editor saves (§3.7).

### 4.7c Paragraphs to add, with drafts (2.2.0)

Editor's Notes suggest **additions only** — what the story could easily add, and where — and, with drafts on, write them. Corrections belong to the typo check (§4.6's conflict finding).

**The default notes prompt** (`default_notes_instructions()`) opens with the job ("a senior editor on a newsroom copy desk, helping a writer grow a draft before it publishes … You never correct or rewrite what is already there.") and asks for two lists, each most useful first:

- `add`: up to 2 new paragraphs that make the story longer and more useful with little effort — background a reader needs (who someone is, what an organization, law or program is, what happened before), how this fits earlier events or a wider pattern, what happens next, or a reaction or affected party the story leaves out. 2.2.2: "Tie each one to this story's news: what led to it, what it changes, what happens next, or who is affected. Skip textbook explainers of a well-known job or institution (what a senator or a chief of staff does) unless the story turns on it." Each has `paragraph` (the one it should follow; 0 = at the end; 2.2.1: "Never break up an exchange: when several paragraphs in a row trade questions and answers, or quote one back-and-forth, name the last of them."), `add` (what it covers, one sentence under 25 words) and `check` (where the writer can confirm its facts, under 20 words: a document, record, announcement, or earlier coverage the story mentions).
- `notes`: up to 5 smaller additions, none repeating an item in `add`: `context`, `question`, `perspective` or `source`, with `paragraph`, `note` and `why` as before.

The rules keep 2.1's (be specific; nothing the story already covers; never invent names, numbers, dates, quotes or sources; substance only; no side-taking; quoted words are someone else's; the draft may be cut off; fewer, better suggestions) and add "Never correct the story: don't point out errors, contradictions, or claims to double-check. The typo check handles those." 2.2.2 adds, after the never-invent rule: "Don't ask for private medical, family, or personal details that the people in the story haven't shared." 2.2.3 adds, after that: "If the piece is written in the first person by someone in it (a guest post, column, or personal essay), make each addition something to ask them for, and skip background their readers already know."

**The drafts block** (`wording_instructions()`), appended when `notes_wording` is on; not editable (2.2.1 added the "Be specific" and "Add facts, not caveats" rules; 2.2.3 the short-draft sentence, "Never pad" and the first-person rule; 2.4.0 replaced the `[TK: …]` blank rule with "Write only what you can write in full", and the short-draft sentence and "Be specific" no longer mention blanks):

```
Drafts. Each item in add also has:
- wording: the new paragraph itself, written in full and ready to insert after the paragraph it names: usually 3 to 5 sentences, 60 to 150 words. Do the heavy lifting; the writer will edit it. Two short paragraphs are fine: separate them with a blank line. When the facts you have make only a sentence or two, write one or two sentences: a short paragraph beats a long one padded out.
Each item in notes also has:
- wording: one or two sentences, under 50 words in all, that the writer could paste into the story to make this addition, written to fit after the paragraph the note names. Leave it empty ("") for source notes, and whenever a useful sentence can't be written.

Rules for wording:
- Use the facts in the story, and background you are sure of that doesn't change with the news: who a long-known person or organization is, what a law, program, place, or term is, what happened years ago. Copydesk highlights every number that isn't in the story so the writer checks it.
- Write only what you can write in full. The writer will copy it, adjust it to their voice, and paste it, so it must have no blanks, placeholders, or brackets to fill in. Anything recent, uncertain, or that may have changed since your training (a current title or office, a latest figure, a date, an outcome, a response, who is doing something now) you know only if the story says it. Never guess it, and never leave a gap for it. If an item needs such a fact, leave its wording empty (""): the item itself tells the writer what to find.
- Be specific. Name the year, the place, the office, the law, the people. Never fall back on a vague phrase such as "earlier reporting has examined" or "questions have been raised": write the specific fact, or leave the wording empty.
- Add facts, not caveats. Every sentence should tell the reader something the story doesn't: who, what, when, where, how, or what happens next. Don't write what the story's sources haven't shown or didn't say, what something doesn't prove or mean, or that two things are separate questions. Weighing the story's claims is the writer's job, not the draft's.
- Never pad. Stop when the facts run out: no sentence about what a fact shows, why it matters, or what it lets readers do.
- Never use quotation marks, write a quotation, or put words in anyone's mouth. Never say that anyone was contacted, declined to comment, or didn't respond.
- Never write in the voice of a piece's first-person author (a guest post, column, or personal essay): what they did, think, or plan is theirs to say. In such a piece, leave every wording empty ("").
- Write it so it reads as if the writer wrote it: match the story's tense, how it names people (full name first, then the form the story uses), how it attributes ("said" or "says"), and its usual sentence length.
- Match the style, not the slant: state facts plainly, with no opinion, commentary, or loaded adjectives, even where the story uses them.
```

**Why background is allowed now:** a paragraph that only restates the story adds nothing, and 2.1's "use only facts already in the story" would leave a draft that is mostly blanks. Background that doesn't change with the news is allowed; anything recent or uncertain was a blank until 2.4.0, and from 2.4.0 means no draft at all. Code can't tell sure background from a guess, so two things back the rule: every number a draft (or a note's wording) uses that the story doesn't have is **highlighted** for the writer to check — 2.1 dropped such wording, which would drop nearly every paragraph of background, since background has years and counts — and the section's disclaimer says "AI drafts — edit them, and check every fact before you publish." Each paragraph to add also says where to check (`check`).

**Validation (`build_adds($raw, $paragraphs, $wording, $title)`):** like `build_notes`: `add` ≤ 300 and `check` ≤ 200 characters at a word boundary (`clip_text()`), near-duplicates dropped, a paragraph outside 1..n → 0 (at the end), an 8-word `excerpt` of the paragraph it follows, at most `ADDS_MAX` (2; from 2.5.0 the count the request asked for, §4.7d), chosen in the model's order and (2.5.1) then sorted into story order (§4.7f). A draft that fails `clean_wording()` is dropped and the suggestion kept.

**`clean_wording($w, $story_numbers, $kind)`** applies §4.7b's checks (plain text, well-formed blanks only, an ending of `.`, `?` or `!`, no double quotation marks, no contact claims) with limits by kind:

| `$kind` | Used for | Max length | Max blanks | Min words outside blanks | A number the story doesn't have |
|---|---|---|---|---|---|
| `''` | a notes job 2.1 started | 400 | 3 | 4 | wording dropped |
| `'note'` | 2.2 notes | 400 | none from 2.4.0 (3 before) | 4 | kept and flagged |
| `'add'` | 2.2 paragraphs to add | `ADD_MAX_CHARS` 1200 | none from 2.4.0 (4 before) | `ADD_MIN_WORDS` 10 (20 before 2.2.3) | kept and flagged |

**No placeholders (2.4.0):** for `'note'` and `'add'`, right after the length check, any match of `PLACEHOLDER_RE` = `/\[\s*TK\b|\bTK\s*:|_{3,}/iu` — a `[TK: …]` blank of any form or length (a bare `[TK]`, lower case, a label over 60 characters), "TK:" without brackets, or a run of three or more underscores — drops the wording with code `placeholder`. "TKO" and a name with single or double underscores pass. A notes job 2.1 started (`''`) still keeps up to three well-formed blanks, as 2.1 did. Wording stored before 2.4.0 keeps its blanks and still shows them marked; the box's blanks line and the typo prompt's TK line are unchanged.

A draft (`'add'`) is first split into paragraphs at line breaks or `<p>` / `<br>` tags, and each part is made plain text on its own; empty parts are skipped, more than `ADD_MAX_PARAS` (2) drops the draft, and the parts are joined with a blank line (`"\n\n"`). **Each** part must end in `.`, `?` or `!`. Other wording is one paragraph (line breaks fold to spaces, as in 2.1).

**Why a draft is missing (2.3.0):** `clean_wording($w, $story_numbers, $kind, &$why)` sets `$why` to the code of the check that dropped the text, in the order they run — `empty` (nothing there, or not a string), `paragraphs` (more than `ADD_MAX_PARAS`), `long`, `placeholder` (2.4.0, `'note'` and `'add'`), `blanks` (2.1 rules only from 2.4.0), `bracket` (a square bracket outside a well-formed blank; under 2.1 rules a blank's label over 60 characters fails `BLANK_RE` and lands here), `ending`, `short`, `quote`, `contact`, `number` (2.1 rules only) — or `''` when it keeps the text. The codes are `NO_DRAFT_REASONS`. When drafts were asked for (`notes_wording` on, and for a note, a type that gets wording — not a source note) and the wording comes back empty, `build_adds()` / `build_notes()` store the code as `nodraft` on the item; a kept draft, drafts off, and a source note have no `nodraft`. The box shows it only as an attribute on the item's `<li>` — `<li class="ogm-eqa-note ogm-eqa-add" data-no-draft="bracket">` — and only when the item has no wording and the code is one of `NO_DRAFT_REASONS` (anything else, including a non-string, gets no attribute). It is never the model's text, and writers don't see it: it is there so whoever inspects the box can tell a model that sent no draft from one whose draft a rule dropped.

**Flags (`unlisted_numbers($w, $story_numbers)`):** the numbers outside blanks (`NUMBER_RE` after `digits_normalized()`, so `250,000` is `250000`) that the title and paragraphs don't have, each once, in order — stored as strings in `flags` on each paragraph to add and each 2.2 note (`[]` without wording).

**The record:** `notes_context()` stores `layout` = `'grow'` in the request context; `finish_notes()` stores a record from such a context with `layout` = `'grow'` and `add` = `build_adds(payload.add)` beside `notes`. A context without `layout` (a job 2.1 started) finishes under 2.1's rules, without `add`. `part_state()` for notes reports `count` = notes + paragraphs to add, and `adds`.

**Display** (`render_notes_html` → `render_add_list`, then `render_note_list`):

```html
<p class="ogm-eqa-disclaimer">AI drafts — edit them, and check every fact before you publish.</p>
<ul class="ogm-eqa-notes ogm-eqa-adds">
  <li class="ogm-eqa-note ogm-eqa-add">
    <div class="ogm-eqa-note-head"><span class="ogm-eqa-note-type">Add after ¶2</span> <span class="ogm-eqa-note-where">“Supporters said the fee will fund…”</span><button type="button" class="button button-small ogm-eqa-copy" data-copy="…" aria-label="Copy suggested paragraphs">Copy</button></div>
    <div class="ogm-eqa-note-text ogm-eqa-add-caption">Explain how downtown parking worked before the fee.</div>
    <div class="ogm-eqa-note-wording ogm-eqa-add-draft">
      <span class="ogm-eqa-note-wording-label screen-reader-text">Suggested paragraphs</span>
      <div class="ogm-eqa-note-wording-text"><p>Downtown meters were removed in <mark class="ogm-eqa-flag">2009</mark>, …</p><p>The fee starts in the spring, …</p></div>
      <p class="description ogm-eqa-flag-hint">Highlighted numbers aren’t in the story — check them before you publish.</p>
    </div>
    <div class="ogm-eqa-note-why ogm-eqa-add-check">Check: City council records.</div>
  </li>
</ul>
<h3 class="ogm-eqa-section-title ogm-eqa-notes-more">Additional notes</h3>
<ul class="ogm-eqa-notes">…</ul>
```

"Add at the end" has no excerpt; one paragraph is labeled "Suggested paragraph". The hint line shows only under wording that has flags, and a 2.2 note's wording shows its flags the same way. `wording_html()` returns one HTML string per paragraph: blanks and flagged numbers are cut out of the text **before** escaping (`htmlspecialchars`, double-encoding on) and wrapped afterwards, so a mark never lands inside an entity — a flagged `039` can't mark the digits of `&#039;`. A flagged number is marked with its commas (`250,000`). Highlights are a pale amber background with a dotted underline, and the hint line says what they mean, so they don't rely on color alone. The paragraphs to add sit under the section's own title, **Editor's Notes**; the notes under **Additional notes**, or with no heading when there's nothing to add. "No suggestions — this story already covers the bases." shows only when both lists are empty. Copy: §3.7.

**The card (2.6.0):** the markup above is 2.6.0's (the paragraphs-to-add list; for the fold that replaced **Additional notes**, §4.7d). Copy moved from the end of the draft into the card's top line, at the right; with a draft, what the paragraph does is a small grey caption (`ogm-eqa-add-caption`); the "Suggested paragraph(s)" label is for screen readers only; and the draft has no inner box — it is set at 14 px like story text, under a coloured bar on the card's left edge. Without a draft, what to add stays at full size. A paragraph's opening words are quoted by `quoted_excerpt()`: when the paragraph itself opens with a quotation mark, its own opening mark (and a closing one at the cut) gives way, so it shows as “We will appeal…” rather than ““We will appeal…”; notes use it too. Wording on a 2.1–2.4 note keeps its label and dashed box. No grey text in the box is lighter than #646970 (WCAG AA on white).

**A customized notes prompt** is still used as written. The schema asks for both lists whatever the prompt says, so replies stay valid, but a prompt written for 2.1 doesn't describe `add`, so expect few paragraphs to add, or none, until it is reset (§9).

### 4.7d Paragraphs to paste (2.5.0)

The paragraphs to add become the point of Editor's Notes: a set number of them, each written out in plain words and placed after a named paragraph, ready to paste. The smaller notes stay as pointers.

**How many:** setting `notes_adds` (§5.2) — Settings → Copydesk box, a **Paragraphs to add** select (`#ogm-eqa-notes-adds`, `ADDS_CHOICES` 1–3) under Include Editor’s Notes; default `ADDS_MAX` (2). `adds_count()` clamps any value to 1–3 (a non-number → 2). `notes_request()['adds']` carries it, `notes_context()` stores it as `adds` with `style` = `'plain'`, and `build_adds()` keeps at most that many, chosen in the model's order (from 2.5.1 shown in story order, §4.7f). The count is a fixed line after the default or custom notes prompt (`adds_instruction($n)`), so it holds with an edited prompt too: "Return exactly 2 items in add, each after a different paragraph." ("Return exactly 1 item in add." for one). The drafts block follows it when drafts are on. The sidebar's glance says "2 drafted paragraphs" (drafts on), "2 paragraphs to suggest" (drafts off) or "Off" ("paragraph" for one).

**The default notes prompt (2.5.0; the `add` description as 2.5.1 changed it and the `paragraph` line as 2.5.2 did, §4.7f)** opens "You are an editor on a newsroom copy desk, helping a writer finish a draft before it publishes. You suggest what to add, and where. You never correct or rewrite what is already there." and describes the paragraphs to add as:

```
add: new paragraphs for the writer to paste in, the best first. Each one moves the story along for the reader: it sums up where things stand, says what happens next or why it matters, says in plain words what something in the story means, connects one part of the story to the next, sets up the quote or section that follows, or gives background a reader needs (who someone is, what an organization, law, or program is, what happened before). Each must tell the reader something the paragraphs around it don't already say: never restate the paragraph it follows. Add new facts only when you are sure of them. With two or more, make them different kinds, not all explanations of a term. Put each one where the story needs a bridge or an explanation, each after a different paragraph. Each has:
- paragraph: the number of the paragraph the new one should follow. Use 0 to add it at the end. Never break up an exchange: when several paragraphs in a row trade questions and answers, or quote one back-and-forth, name the last of them. Don't split one speaker's words either: when a paragraph reports or leads into what someone said and the next one quotes them, name the last paragraph of that quote.
- add: what the new paragraph does, in one short sentence of under 15 words, such as "Sums up the fight over the fee."
- check: where the writer can confirm any fact it adds that the story doesn't have, in under 20 words, such as a document, record, or announcement. Leave it empty ("") when it uses only the story's facts.
```

`add` is now what the new paragraph does, in one short sentence of under 15 words, such as "Sums up the fight over the fee." (was what it covers, under 25 words), and `check` is left empty ("") when the paragraph uses only the story's facts — the box then shows no Check line. `notes` are "up to 5 smaller suggestions". 2.2.2's tie-to-the-news sentence and its "skip textbook explainers" are gone: summing up and explaining the story's own facts is now what's wanted. The rules keep the rest (be specific; nothing the story already covers; never correct; never invent names, numbers, dates, quotes or sources; no private details; ask a first-person author; quoted words are someone else's; the draft may be cut off) and end "For notes, fewer, better suggestions beat many weak ones. If the story already covers the bases, return few or none." A saved copy of 2.2.3–2.4's default follows the new one (`PAST_DEFAULT_PROMPTS`, `tests/fixtures/notes-prompt-2.2.3.txt`).

**The drafts block (2.5.0, with 2.5.1's two rules, §4.7f)**, appended when `notes_wording` is on, not editable. It asks for wording on the paragraphs to add only, and replaces 2.4's rules (write only what you can write in full; be specific; add facts, not caveats; never pad) with plain-language ones:

```
Drafts. Each item in add also has:
- wording: the new paragraph itself, written in full and ready to paste after the paragraph it names. It must read well on its own, with nothing to change: usually 3 to 6 short sentences, 40 to 90 words. Two short paragraphs are fine: separate them with a blank line.

Rules for wording:
- Write in plain words, at about a 5th-grade reading level: short sentences (most under 15 words), everyday words, one idea per sentence. If you need a word a 10-year-old wouldn't know, say what it means.
- Always write it, except in a first-person piece (below). It doesn't need new facts: saying what the story's facts add up to, or what they mean for the reader, is enough. But never repeat the paragraph it follows or the one after it: every sentence tells the reader something those paragraphs don't.
- Make every sentence count. Don't pad with a sentence that only restates another or says nothing specific, and don't end on one, such as "This marks an important step." End on a fact, what it means, or what comes next.
- Use only the facts in the story, plus background you are sure of that doesn't change with the news: who a long-known person or organization is, what a law, program, place, or term is, what happened years ago. Copydesk highlights every number that isn't in the story so the writer checks it.
- Never guess anything recent or uncertain that the story doesn't say: a current title or office, a latest figure, a date, an outcome, a response, who is doing something now. Write around it with what you do know. Never leave a blank, placeholder, or bracket to fill in.
- Never use quotation marks, write a quotation, or put words in anyone's mouth. Never say that anyone was contacted, declined to comment, or didn't respond.
- Don't hedge or argue with the story: no sentences about what its sources haven't shown, what something doesn't prove, or that two things are separate questions.
- Never write in the voice of a piece's first-person author (a guest post, column, or personal essay): what they did, think, or plan is theirs to say. In such a piece, leave every wording empty ("").
- Make it read as if the writer wrote it: match the story's tense and tone, how it names people (the form the story uses), and how it attributes ("said" or "says"). Don't add opinions or claims of your own.
```

"Always write it" is the change that matters: 2.4 left a paragraph without a draft whenever a fact was missing; 2.5 writes around the missing fact with what the story does say. The safety rules stay: no quotation marks, no contact claims, nothing recent or uncertain guessed, no blank or placeholder (code still drops one, `data-no-draft="placeholder"`), nothing in a first-person author's voice. `clean_wording()`'s limits are unchanged (§4.7c), and numbers the story doesn't have are still highlighted.

**Notes aren't drafted.** The schema's `notes` items never have `wording` (2.2–2.4 had it with drafts on), and `finish_notes()` ignores any note wording a 2.5 job gets back, so notes have no Copy button and no `nodraft`. The record stores `style` = `'plain'`. A notes job 2.4 started (no `style` in its context) finishes as 2.4 did: its notes keep their wording, and it keeps at most `ADDS_MAX` paragraphs.

**Display:** the paragraphs to add come first, under the section's own title; the notes follow inside a disclosure, closed by default:

```html
<details class="ogm-eqa-more"><summary class="ogm-eqa-more-toggle">More suggestions (5)</summary><ul class="ogm-eqa-notes">…</ul></details>
```

With no paragraphs to add, the notes show unfolded; with no notes, there's no fold. This applies to every record with `layout` = `'grow'`, including ones 2.2–2.4 stored (their **Additional notes** heading is gone). The screen-reader announcement says "Editor’s Notes: 2 paragraphs to add, 5 more suggestions." The empty state says "Paragraphs to paste into this story, written out for you in plain words, plus more suggestions: context, open questions, other perspectives, and sources. Copydesk never changes your post." The drafts checkbox is labeled "Write the paragraphs out, ready to paste", with the help text "Writes each paragraph in full, in plain words at about a 5th-grade reading level, ready to copy and paste. It sums up, explains, or connects the story’s own facts, and adds a new fact only when the AI is sure of it — nothing to fill in, and nothing guessed. Numbers that aren’t in the story are highlighted to check. Off: each suggestion says what the paragraph should cover, for the writer to write."

### 4.7e Characters the database can't hold (2.5.0)

A WordPress site whose tables are still utf8mb3 can't store a 4-byte UTF-8 character — emoji, flags, some CJK — and `wpdb` then refuses the **whole** value without an error (`update_post_meta()` returns false). WordPress protects post content itself by storing such characters as entities (`wp_encode_emoji()`), but Copydesk decodes entities when it prepares text (§4.1), so the paragraphs in a notes job, a typo job's text, a report quoting the text, or a draft could carry the character and be lost. A lost job showed as "cut off" (§3.4): nobody could finish it, and its cost went unrecorded.

- **`storable($v)`** writes each character from U+10000 to U+10FFFF (`ASTRAL_RE`) as a lowercase hex entity (`👀` → `&#x1f440;`), through nested arrays, leaving keys, other characters and non-strings as they are. It wraps the five writes that carry text from a story or a model: the typo job (`_ogm_eqa_scan_job`), the report (`_ogm_eqa_report`) and its error (`_ogm_eqa_error`), the notes job (`_ogm_eqa_notes_job`), the notes record (`_ogm_eqa_notes`) and the notes error.
- **`restored($v)`** turns back only that exact form — `&#x` + 5 or 6 lowercase hex digits for U+10000–U+10FFFF — so a BMP entity, an upper-case or zero-padded one, or one past U+10FFFF stays as written. `read_job()` restores a job, so a finishing job sees the text that was sent, and the box restores the report, both errors and the notes record before rendering, so the emoji shows as itself and Copy (`data-copy`) gets it too (`wording_html()` double-encodes, so an unrestored entity would show as typed).
- **What's sent is unchanged:** the request carries the character itself; only storage changes.
- **A write the database still refuses** is no longer silent. A job that can't be stored is cancelled at once (`stop_unstored_job()`: `openai_cancel()`, and any usage it reports goes in the ledger as that part), and the part fails with `STORE_FAILED`: "Copydesk couldn’t save this check in the database, so it was stopped. Please try again." A finished notes record that can't be stored fails the same way, so the box shows the error rather than the older record. The reason (`$wpdb->last_error`) goes to the debug log.

### 4.7f Drafts that move the story along, in story order (2.5.1, 2.5.2)

**Prompt (`default_notes_instructions()`):** the `add` description (§4.7d) drops 2.5.0's "It can simply retell the story's own facts more plainly" and adds three things: "says what happens next or why it matters" among what a paragraph can do; "Each must tell the reader something the paragraphs around it don't already say: never restate the paragraph it follows."; and "With two or more, make them different kinds, not all explanations of a term." Summing up where things stand is still wanted. A saved copy of 2.5.0's default follows the new one (`PAST_DEFAULT_PROMPTS`, `tests/fixtures/notes-prompt-2.5.0.txt`).

**Drafts block (`wording_instructions()`, fixed, so it holds with an edited prompt):** "Always write it" gains "But never repeat the paragraph it follows or the one after it: every sentence tells the reader something those paragraphs don't.", and a new rule follows it: "Make every sentence count. Don't pad with a sentence that only restates another or says nothing specific, and don't end on one, such as "This marks an important step." End on a fact, what it means, or what comes next."

**Story order (`build_adds()`):** the paragraphs to add are chosen as before — in the model's order, its best first, up to the count asked for — and then sorted by the paragraph each follows, "at the end" (0) last. The sort is stable (PHP 8), so two for the same paragraph keep the model's order. Only new checks are sorted: a stored record shows in the order it was stored. The smaller notes keep the model's order (most useful first).

**One speaker (2.5.2):** the `paragraph` line, after the exchange rule (2.2.1), adds "Don't split one speaker's words either: when a paragraph reports or leads into what someone said and the next one quotes them, name the last paragraph of that quote." It is in the editable prompt, as the exchange rule is, so an edited prompt keeps its own words. A saved copy of 2.5.1's default follows the new one (`PAST_DEFAULT_PROMPTS`, `tests/fixtures/notes-prompt-2.5.1.txt`).

### 4.8 Model choice & reasoning effort

One model per provider, used by both parts. **The Effort setting applies to Editor's Notes only (2.0.0)**: typo checks always use Auto (`request_effort($s, 'scan')` passes `''`), which resolves to Low or the model's nearest level — thinking harder doesn't find more typos, it just makes writers wait. (1.16.0 applied an explicit Effort to both.)

- **Recommended model:** `RECOMMENDED_MODELS` = `gpt-6-luna` / `claude-haiku-5-5` — current, low-cost, strict structured outputs. Tagged "— recommended" in the dropdown and the new-install default. Existing saved models are never changed. A site from before 1.16.0 that never saved Settings keeps that era's defaults (`LEGACY_DEFAULT_MODELS`: `gpt-4o-mini` / `claude-haiku-4-5`): `settings()` applies them while the ledger is still at schema `'1'`, and `maybe_upgrade()` records option `ogm_eqa_legacy_defaults` = `'1'` (only when a model key is missing) before the schema moves on.
- **Effort levels:** `EFFORT_LEVELS` = none, minimal, low, medium, high, xhigh, max. `effort_levels($provider, $model)` returns what a model accepts (`[]` = no effort control, nothing sent). Live data first: Anthropic's `/v1/models` entries may carry `capabilities.effort.{level}.supported`; `fetch_anthropic_models()` records them in the model cache's `effort` map. Otherwise the built-in table (from the providers' model pages, Nov 2026):

| Models | Levels |
|---|---|
| GPT-6 Sol / Terra / Luna (incl. 6.1 Terra), GPT-5.6 Sol / Terra / Luna | none, low, medium, high, xhigh, max |
| GPT-6 Astra, GPT-6.1 Sol, any other GPT-6+ id (incl. future 6.x minors such as 6.2 Luna) | low, medium, high, xhigh, max |
| GPT-5.2 – 5.5 (incl. 5.4 mini/nano) | none, low, medium, high, xhigh |
| GPT-5.1 | none, low, medium, high |
| GPT-5, 5-mini, 5-nano | minimal, low, medium, high |
| o-series | low, medium, high |
| GPT-4.x, `*-chat-latest` | — |
| Claude 5.x (Fable, Mythos, Opus, Sonnet, Haiku), Opus 4.7 / 4.8 | low, medium, high, xhigh, max |
| Opus 4.6, Sonnet 4.6 | low, medium, high, max |
| Opus 4.5 | low, medium, high |
| Haiku 4.5, Sonnet 4.5 and older | — |

  Filter: `ogm_eqa_effort_levels($levels, $provider, $model)`; unknown values are dropped and the order normalized.
- **Resolution:** `resolve_effort($provider, $model, $chosen, $job)` — `''` (Auto) → `AUTO_EFFORT[$job]` (scan `low`, notes `medium`); a level the model lacks → `nearest_effort()` (closest rank; ties go to the lower level). `sanitize_settings()` stores explicit choices already clamped to the chosen model; `request_effort()` re-resolves at call time.
- **OpenAI (`apply_openai_effort`):** models with effort levels are reasoning models → `reasoning.effort` and never `temperature` (OpenAI: drop `temperature` whenever effort isn't `none`); others → `temperature` (0 for scans, 0.3 for notes).
- **Anthropic (`apply_anthropic_effort`):** `output_config.effort` when supported. Opus 4.6–4.8 and Sonnet 4.6 only think when asked, so an **explicit** level also sends `thinking: {type: adaptive}`; Auto leaves thinking off there. Claude 5 models think by default; no `thinking` key is sent.
- **Thinking headroom (`thinking_allowance`):** reasoning tokens share the output cap, so the cap = report cap + minimal 1000 / low 2000 / medium 6000 / high 12000 / xhigh 24000 / max 32000. A ceiling, not a charge.
- **Timeouts (`effort_request_options`):** typo checks 45 s × 3 (always Auto → Low or below); the part lock and `set_time_limit()` cover every attempt (§3.3). Notes 90 / 120 / 170 s, fast-failure retry only (§4.7). `request_wall_time($opts)` = the longest a request can take (attempts, backoff, `retry_within`); the part locks are sized from it. These bound **direct** requests: Anthropic, or OpenAI when background mode is off or refused. OpenAI requests normally run as background jobs (§4.9), so no PHP request waits on the model for longer than the inline wait. A direct request can still outlast the host (some managed hosts kill PHP at ~40 s with a 502) or a proxy (Cloudflare, ~100 s): the JS then explains the 502 and frees the lock, or keeps checking after a proxy timeout (§3.7). The settings help says so.
- **UI:** an **Effort** row under each provider's model (`<provider>_effort`). The model `<select>` carries `data-effort-map` (model → levels) and `data-recommended`; the JS rebuilds the effort options on model change and after Refresh (the AJAX response includes `effort` and `recommended`), keeping the nearest valid level. A model with no levels disables the select and shows a one-line explanation. Its help text says Effort applies to Editor's Notes and typo checks always use Low. Sidebar "At a glance" shows it as "Effort (notes)".
- **Model list:** `fetch_openai_models()` also drops `codex`, `deep-research`, `computer-use`, `chat-latest`, `chatgpt-`, and `-pro` models. `rank_openai_models()` sorts by generation (major·minor) then tier (astra > sol > base > terra > mini > luna > nano); `rank_anthropic_models()` puts Fable/Mythos above Opus > Sonnet > Haiku. Both end in `cap_models()`: 12 entries that always include the recommended model and up to three newest low-cost models (luna/mini/nano, haiku), in ranked order. Cached lists carry `v` = `MODELS_CACHE_VERSION` (2); `models_cache()` ignores an entry with a lower or missing `v` (a 1.15 list kept `-pro`/codex models and ranked no GPT-6 model), so the seed list shows until the next refresh.

### 4.9 Background jobs — OpenAI

Some hosts stop a PHP request after a fixed wall time. One managed host kills it at ~40 s with a 502 HTML page, no PHP log, and no shutdown handlers, so a Medium-or-higher notes request died mid-flight and its lock stood for minutes. OpenAI requests therefore run in Responses **background mode**; Anthropic has no equivalent and stays a direct request.

- **When (`use_background($provider, $model)`):** OpenAI only; not while transient `ogm_eqa_no_bg_{md5(model)}` is set; filter `ogm_eqa_background($on, $model)`, default true.
- **Start (`openai_start_background`):** the usual request body plus `background: true`, through `request_json()` with `BG_START_OPTS` (20 s timeout, 2 attempts, no transport retry, `retry_within` 10 s). It returns the response JSON (`queued` / `in_progress` and an `id`). A 400 whose `param` or message mentions "background" sets the `no_bg` transient for a day and returns `ogm_eqa_no_background`; the caller then sends the direct request in the same click. Other non-2xx → `ogm_eqa_http_error`; no `id` → `ogm_eqa_bad_json`.
- **Job record:** post meta `_ogm_eqa_scan_job` / `_ogm_eqa_notes_job` (`wp_slash`ed), holding the request context (provider, model, effort, content hash, token cap, truncation signature or paragraph count), plus `id` and `started`, and (2.6.2, `job_origin()`) `by` (the starter's first role, `user_role()`; `none` without one), `uid` and `fp` (`body_fp()`: the first 12 hex digits of the SHA-256 of the request body's JSON, before `background` is added — the same for two requests that send the AI exactly the same thing). A scan job also keeps the prepared text, which the issue validation needs on arrival. Never a provider response.
- **Check (`poll_openai_job`):** `GET /v1/responses/{id}`, 15 s timeout.
  - `queued` / `in_progress` → not done (2.6.2: with that `status`).
  - Any other status → done. The raw body goes through the same `parse_openai_typos()` / `parse_structured()` as a direct reply; `failed` and `cancelled` produce `openai_job_failure()` messages.
  - 404, or another 4xx except 408/409/429 → `ogm_eqa_job_lost`, which ends the job with a plain message.
  - 5xx, a transport error, or non-JSON → `ogm_eqa_poll_failed`, which leaves the job for the next check.
- **Advance (`advance_job`):** re-reads the job (after `wp_cache_delete`), checks it, and repeats every 2 s until `$wait` seconds have passed, then returns `'pending'`. A job that is finished, lost, or older than `job_max_age()` is finished by exactly one caller:
  - **Sent again when never started (2.6.3, `rescue_job()`):** only from the page's status checks (`ajax_check_status`) and the backstop (`job_poll`) — `advance_scan_job()` / `advance_notes_job()` with `$rescue` true — never a part's own request (it holds the part's lock). A check that finds the job `queued` at least `queue_max_wait()` seconds after `started` (`QUEUE_MAX_WAIT` 30; filter `ogm_eqa_queue_max_wait($seconds, 'scan' | 'notes')`, 0 = off, else at least 10) — checked before the cutoff, so a queued job past it is sent again too:
    1. Takes the part's lock (`ogm_eqa_{part}_lock_{post}`) with the job's check id as its value (a fresh random token when the job has no usable one, also set as the job's `check_id`), for `request_wall_time()` of the request options + 30 s. A lock already held (a new check of that part is running) → leave the job be: the check goes on as usual.
    2. Wins `claim_job()`, or frees the lock and returns `'pending'` (another request is finishing it).
    3. Opens the part's run (`_ogm_eqa_{typos|notes}_run` = `{id: token, done: false}`), so `run_in_flight()` shows the part as running while the job meta is gone — also for a later check that attached to the job (its run was already closed).
    4. Cancels the job. A cancel reply that is already `completed` / `incomplete` / `failed` (it ended just then): the job is collected with one more check and finished as usual — not sent again. Otherwise any usage the cancel reports is billed, and the job is logged with end `resent`.
    5. `ignore_user_abort(true)`, `set_time_limit()` for the request, then the direct request: `resend_typos()` (the job's own text, model, token cap and effort — the same body as the job's, `background` aside) or `resend_notes()` (rebuilt from the job's title, paragraphs, effort, wording and paragraphs-to-add count; `notes_opts()`, the same options a notes request always gets, with the timing overridden). Request options (`rescue_request_options()`): the usual timeout for the kind and effort (typos 45 s; notes 90 / 120 / 170), 2 attempts with `retry_within` 10 — a timeout isn't retried; a filter's longer notes timeout is not used, so the request stays inside the lock. Not sent: the post is gone or now password-protected (typos: the run is closed; notes: the error says so), or the monthly budget is spent (`budget_message()`, the error says so).
    6. The reply goes through the usual finish (`apply_scan_result()` / `finish_notes()`: the result, its cost, the run closed); `log_direct()` adds an entry with end `direct` or `direct_error`, `took` = the request's own time, `waited` / `oa` null, `tier` '', `think` null (a direct reply's thinking isn't counted), and `fp` of the body actually sent. The lock is freed in a `finally`.
    - **One per page request** (`self::$resent`, reset at the start of each status check and backstop run): with both parts queued, typos go first and the notes at the next check (3 s later), so no single request makes two direct requests in a row.
    - **A host that kills PHP mid-request** (~40 s) leaves the run open and the lock held: the page's next checks still show the part running (a status check that failed — a 502 included — is simply repeated), and when the lock expires `settle_cut_off_run()` stores "the server may have cut the request off". The JS gives a status check 60 s (2.6.3; 30 before), so one that sends a request again usually returns the result itself.
    - Should the cancel itself fail (no reply), OpenAI may still run the job; its cost then goes unrecorded. Rare, and the result is never lost: the direct request's is stored.
  - **Cutoff (`job_max_age($meta_key, $job)`, 2.6.2):** a typo job, `JOB_MAX_AGE` (180 s from 2.6.3; 900 before) at any effort; a notes job, by its stored effort — `NOTES_MAX_AGE` (`high` 300, `xhigh` 600, `max` 900), else `NOTES_MAX_AGE_DEFAULT` (180: Auto, i.e. Medium, Low, Minimal). Filter `ogm_eqa_job_max_age($seconds, 'scan' | 'notes', $effort)`, clamped to 60–3600. Before 2.6.2 both kinds stopped at 900 s.
  - Over age, the job is cancelled (`POST …/cancel`) with error `ogm_eqa_too_slow` — "The AI was still working after N minutes, so Copydesk stopped it. Try again, or choose a lower Effort in Copydesk → Settings." for notes; "…choose a faster model…" for typos (2.6.3: Effort applies to notes only) (`cutoff_message()`, `minutes_phrase()`; "15 minutes" before 2.6.2). A job still `queued` at its cutoff (2.6.3: the rescue is off, or never got the lock) gets `ogm_eqa_not_started` instead — "OpenAI still hadn't started on this after N minutes — its queue was busy — so Copydesk stopped waiting. Try again in a minute." — with no settings advice; usage is billed only when the reply has ended (`cancelled`, or already `completed` / `incomplete` / `failed`). `openai_cancel()` also returns the reply's `status`, `tier` (`service_tier`) and `reasoning_tokens` (2.6.2).
  - **Seen running (2.6.2, `note_job_running()`):** a check that finds the job `in_progress` sets transient `ogm_eqa_run_{md5(id)}` = now (2 hours), once; so does a start reply that is already `in_progress`. Never the job's meta (a write during a check could bring back a job another request just claimed).
  - **Request log (2.6.2, `log_request()`):** the caller that claims the job adds one entry to option `ogm_eqa_request_log` (autoload off) before `$finish` runs: `t`, `post`, `part` (`typos` | `notes`), `model`, `effort`, `by`, `uid`, `fp`, `took` (claim time − `started`), `waited` (seen-running time − `started`, or null when never seen running — it went from queued to finished between checks), `oa` (`completed_at` − `created_at` when OpenAI sends both), `tier`, `in`, `out`, `think` (`output_tokens_details.reasoning_tokens`), and `end` — the reply's `status` (`completed` / `incomplete` / `failed` / `cancelled`), `stopped` (too slow, from the cancel reply), `unstarted` (2.6.3: still queued at the cutoff), `resent` (2.6.3: sent again directly; then a `direct` or `direct_error` entry from `log_direct()`), `replaced` (a newer version's check cancelled it: `run_typos` / `run_notes`) or `lost`. Newest first, `REQUEST_LOG_MAX` (50) kept; a non-array option starts over. Then the transient is deleted. Only these derived values are stored: no text, no response. Two jobs finishing in the same instant can drop one entry (get-then-set); accepted for a diagnostic.
  - The finisher must win `claim_job()`: transient `ogm_eqa_fin_{md5(id)}` (60 s, left to expire), then a fresh re-read must still show the same `id` before the meta is deleted. Callers that lose return `'pending'`.
- **Inline wait (`inline_wait($context)`):** clicks wait 10 s, cron 20 s, both well under a 40 s kill. Filter `ogm_eqa_inline_wait($seconds, $context)`, with context `typos`, `notes` or `cron` (the backstop waits half the cron wait per kind, §3.5). Status requests pass 0, which means one check.
- **Typos (`run_typos`):** a running job for the same content hash and model is attached to (the run is marked done; its result lands when the job finishes); a job for older content or another model is claimed and cancelled (partial usage billed), and a new one starts with the prepared text in its record. Still pending after the click wait → the backstop is scheduled (§3.5). The finisher (`advance_scan_job`) parses and calls `apply_scan_result()`, the same code as the direct path; if the post was deleted or password-protected meanwhile, it records only the cost. A job started by 1.16 (no `sig` / `check_id` in its record) finishes the same way, without a reuse signature.
- **Notes:** see §4.7.
- **Billing:** a finished job writes exactly one ledger row, and so does a failed or cancelled job that reports usage. Status checks are free: retrieving a response isn't billed.
- **Data:** background mode needs OpenAI to hold the request and reply until Copydesk collects them. Copydesk doesn't send `store`, so the Responses API default applies, as it always has.
- **Browser:** see §3.7. A job left behind (the writer closed the tab) is finished by the next status check — the section renders `data-pending="1"` and the JS checks on load — or by the backstop (§3.5).

---

## 5. Data model

### 5.1 Post meta

| Key | Meaning |
|---|---|
| `_ogm_eqa_report` | Numbered text report (or "No typos or grammar errors found."; 1.x: "No obvious typos detected.") |
| `_ogm_eqa_issue_count` | Integer issue count (the pill: "N to fix") |
| `_ogm_eqa_last_scanned_gmt` | Last successful typo check, `Y-m-d H:i:s` **GMT** |
| `_ogm_eqa_scanned_hash` | SHA-256 of the last-checked prepared text (the stale line) |
| `_ogm_eqa_typos_sig` | Reuse signature of the stored typo result (2.0.0, §4.2) |
| `_ogm_eqa_model` | Model used for the last typo check |
| `_ogm_eqa_cost_micros` | Estimated cost of the last typo check |
| `_ogm_eqa_error` / `_ogm_eqa_error_gmt` | Last typo-check error and its time (cleared at the start of each typo check) |
| `_ogm_eqa_last_trigger_user_id` | Who last ran a typo check |
| `_ogm_eqa_checks` | Recent counted checks (2.0.0, §3.2): `[{id, t, u, parts}]` |
| `_ogm_eqa_typos_run` / `_ogm_eqa_notes_run` | The check each part last ran for: `{id, done}` (2.0.0, §3.3) |
| `_ogm_eqa_notes` | Editor's Notes record: `notes[]` (type, paragraph, excerpt, note, why, + `wording` from 2.1.0, `''` = none), `gmt`, `hash`, `provider`, `model`, `effort`, `cost` (micros), `paragraphs`, + from 2.1.0 `order` (`'rank'`) and `wording` (1/0: requested), + from 2.2.0 `layout` (`'grow'`), `add[]` (paragraph, excerpt, add, check, wording, flags) and each note's `flags` (numbers to check, §4.7c), + from 2.3.0 `nodraft` on a paragraph to add or note whose draft was asked for but dropped (a `NO_DRAFT_REASONS` code, §4.7c), + from 2.5.0 `style` (`'plain'`: notes weren't drafted, §4.7d). Stored with `wp_slash()` so backslashes survive, and (2.5.0) characters outside the BMP as entities (§4.7e). |
| `_ogm_eqa_notes_error` | Last notes error: `{message, gmt}` (2.0.0, §4.7) |
| `_ogm_eqa_scan_job` / `_ogm_eqa_notes_job` | Running OpenAI background job for that part (§4.9): request context (incl. `sig` and `check_id` from 2.0.0; notes: `title` and `wording` from 2.1.0, `layout` from 2.2.0, `style` and `adds` from 2.5.0), the prepared text (typos), `id`, `started`, and `by`, `uid`, `fp` from 2.6.2. Characters outside the BMP stored as entities (2.5.0, §4.7e). Deleted by the request that finishes it. |
| `_ogm_eqa_truncated_sig` | 1.16.0 only (§4.2); no longer written, deleted on uninstall |

Timestamps are stored in GMT and **displayed** in the site's timezone.

### 5.2 Settings (`ogm_eqa_settings` option, array)

| Key | Default | Notes |
|---|---|---|
| `provider` | `openai` | `openai` or `anthropic` |
| `openai_api_key` | `''` | Overridden by `OGM_EQA_OPENAI_API_KEY` constant at runtime |
| `openai_model` | `gpt-6-luna` | OpenAI model (`RECOMMENDED_MODELS`; was `gpt-4o-mini` before 1.16.0 — saved values are kept) |
| `openai_effort` | `''` | Reasoning effort for **Editor's Notes**; `''` = Auto. See §4.8. |
| `anthropic_api_key` | `''` | Overridden by `OGM_EQA_ANTHROPIC_API_KEY` constant at runtime |
| `anthropic_model` | `claude-haiku-5-5` | Anthropic model (was `claude-haiku-4-5` before 1.16.0) |
| `anthropic_effort` | `''` | Reasoning effort for **Editor's Notes**; `''` = Auto. |
| `max_output_tokens` | `1000` | Per-check reply length cap for the typo check (length of one post's fix list — **not** a time-based budget). Clamped to `MIN_TOKENS`–`MAX_TOKENS` (300–2000) at save **and** call time |
| `post_types` | `['post']` | Which post types show the Copydesk box |
| `strip_html` | `1` | Strip HTML before checking |
| `check_limit` | `3` | Checks per post per window, 0–20; 0 = no limit (2.0.0, §3.6) |
| `check_window` | `20` | The window in minutes, 1–1440 (2.0.0) |
| `monthly_budget_usd` | `0` | Optional cap on estimated spend per UTC month; `0` = no cap. When reached, checks are refused before any request. |
| `custom_instructions` | `''` | Admin-edited typo & grammar prompt; `''` = use `default_typo_instructions()` (tracks plugin updates). See §4.6. |
| `notes_enabled` | `1` | "Include Editor’s Notes" (2.0.0: on for new installs; was `0`). A saved value is kept; with no saved value, option `ogm_eqa_notes_off_default` = `'1'` (set by the 2.0 upgrade, §11) makes `settings()` read it as `0`. |
| `notes_instructions` | `''` | Admin-edited Editor's Notes prompt; `''` = use `default_notes_instructions()`. |
| `notes_wording` | `1` | "Write the paragraphs out, ready to paste" (2.5.0, §4.7d; 2.2.0: "Draft the paragraphs for writers to paste", §4.7c; 2.1.0: "Suggest wording writers can paste", §4.7b); on for new and existing installs; checkbox → 0/1 |
| `notes_adds` | `2` | "Paragraphs to add" (2.5.0, §4.7d): 1–3; out of range → the nearest end, missing or not a number → 2 |

**Removed in 2.0.0:** `trigger_statuses` and `rescan_on_update` (the automatic scan) are no longer read, and `sanitize_settings()` drops them on the next save. `settings()` no longer maps the ≤ 1.5.0 `scan_on_*` keys.

**Legacy migration:** installs from ≤ 1.3.0 stored a single `api_key` / `model`
(OpenAI). `settings()` maps these to `openai_api_key` / `openai_model` on read,
so upgrades are seamless.

Each provider's model is chosen from a dropdown populated by
`get_model_choices($provider)`: the cached list (or the provider's
`SEED_MODELS_*` seed list if never refreshed), always including the
currently-saved value. The cache is **per-provider**, in a separate option:

| Option | Shape |
|---|---|
| `ogm_eqa_models` | `['openai' => ['ids'=>string[],'updated'=>int,'effort'=>[],'v'=>2], 'anthropic' => ['ids'=>string[],'updated'=>int,'effort'=>[lowercase id => string[] levels],'v'=>2]]` (`effort` = live capability data, Anthropic only; `v` = `MODELS_CACHE_VERSION` — entries without it are ignored; both 1.16.0) |
| `ogm_eqa_legacy_defaults` | `'1'` on a pre-1.16 site that never saved a model (1.16.0, §4.8) |
| `ogm_eqa_version` | The last plugin version whose upgrade steps ran (2.0.0, §11) |
| `ogm_eqa_notes_off_default` | `'1'` on a site upgraded to 2.0 that never chose a notes setting (§5.2) |
| `ogm_eqa_request_log` | The last 50 finished OpenAI background requests, newest first, autoload off (2.6.2, §4.9) |

### 5.3 Constants

- `OGM_EQA_VERSION` — `'2.6.2'`; used as the asset cache-buster and by the upgrade gate (§11).
- `OGM_EQA_OPENAI_API_KEY` — optional `wp-config.php` constant; takes precedence over the stored OpenAI key.
- `OGM_EQA_ANTHROPIC_API_KEY` — optional `wp-config.php` constant; takes precedence over the stored Anthropic key.
- Class constants (2.0.0): `CHECK_TTL` = 600 (a check id is good for 10 minutes; also the minimum time `_ogm_eqa_checks` entries are kept), `CHECKS_KEPT` = 20, `NO_TYPOS` = the clean report text, `POLL_HOOK` = `ogm_eqa_job_poll`, `LEGACY_SCAN_HOOK` / `LEGACY_POLL_HOOK` = the 1.x hooks the upgrade unschedules.
- Class constants (2.1.0, §4.7b): `WORDING_MAX_CHARS` = 400, `WORDING_MAX_BLANKS` = 3, `WORDING_NO_TYPES` = `['verify', 'source']`, `BLANK_RE`, `LEFTOVER_BLANK_RE`, `CONTACT_RE`.
- Class constants (2.1.1): `NOTES_TOP` = 3 (the Top Editor's Notes group, §4.7b), `NUMBER_RE` (§4.7b rule 6), `PAST_DEFAULT_PROMPTS` (SHA-256 of past default typo prompts, §4.6).
- 2.2.1: `PAST_DEFAULT_PROMPTS` adds the 2.2.0 notes prompt (`tests/fixtures/notes-prompt-2.2.txt`). No other constants changed.
- 2.2.2: `PAST_DEFAULT_PROMPTS` adds the 2.2.1 notes prompt (`tests/fixtures/notes-prompt-2.2.1.txt`). No other constants changed.
- 2.2.3: `ADD_MIN_WORDS` = 10 (was 20); `PAST_DEFAULT_PROMPTS` adds the 2.2.2 notes prompt (`tests/fixtures/notes-prompt-2.2.2.txt`).
- 2.3.0: `NO_DRAFT_REASONS` = `['empty', 'paragraphs', 'long', 'blanks', 'bracket', 'ending', 'short', 'quote', 'contact', 'number']` (§4.7c); `PAST_DEFAULT_PROMPTS` adds the 2.2.x typo prompt (`tests/fixtures/typo-prompt-2.2.txt`).
- 2.4.0: `PLACEHOLDER_RE` (§4.7c); `NO_DRAFT_REASONS` adds `placeholder` after `long` (11 codes); `ADD_MAX_BLANKS` removed (a draft has no blanks). `WORDING_MAX_BLANKS` and `BLANK_RE` now apply only to a notes job 2.1 started. No prompt hash changed: the drafts block isn't part of the editable notes prompt.
- 2.5.0: `ADDS_CHOICES` = `[1, 2, 3]` and `ADDS_MAX` (2) is now `notes_adds`' default (§4.7d); `ASTRAL_RE` = `/[\x{10000}-\x{10FFFF}]/u` and `STORE_FAILED` (§4.7e); `PAST_DEFAULT_PROMPTS` adds the 2.2.3–2.4.x notes prompt (`tests/fixtures/notes-prompt-2.2.3.txt`).
- 2.5.1: `PAST_DEFAULT_PROMPTS` adds the 2.5.0 notes prompt (`tests/fixtures/notes-prompt-2.5.0.txt`); `ADDS_MAX`'s comment notes the story order (§4.7f).
- 2.5.2: `PAST_DEFAULT_PROMPTS` adds the 2.5.1 notes prompt (`tests/fixtures/notes-prompt-2.5.1.txt`). No other constants changed.
- 2.6.0: no constants changed (the box's look only; no prompt changed).
- 2.6.1: no constants changed.
- 2.6.2 (§4.9): `NOTES_MAX_AGE` = `['high' => 300, 'xhigh' => 600, 'max' => 900]`, `NOTES_MAX_AGE_DEFAULT` = 180, `REQUEST_LOG` = `'ogm_eqa_request_log'`, `REQUEST_LOG_MAX` = 50; `JOB_MAX_AGE` (900) now applies to typo jobs only.
- Class constants (2.2.0, §4.7c): `ADDS_MAX` = 2, `MORE_NOTES_MAX` = 5, `NOTE_TYPES_ASKED` = `['context', 'question', 'perspective', 'source']`, `ADD_MAX_CHARS` = 1200, `ADD_MAX_BLANKS` = 4 (removed in 2.4.0), `ADD_MIN_WORDS` = 20 (10 from 2.2.3), `ADD_MAX_PARAS` = 2. `NOTES_MAX` (8) now applies only to jobs 2.1 started, and `NOTES_TOP` (3) only to 2.1 records. `PAST_DEFAULT_PROMPTS` adds the 2.1 typo prompt and the 1.16–2.0 and 2.1 notes prompts (§4.6).

### 5.4 Hooks / identifiers

- **AJAX** (all: nonce `ogm_eqa_check`, per-post `edit_post`, an enabled post type — §3.2):
  - `ogm_eqa_check` → `ajax_check()`: start a check (§3.2).
  - `ogm_eqa_check_typos` / `ogm_eqa_check_notes` → `run_part()`: one part of a counted check (§3.3).
  - `ogm_eqa_check_status` → `ajax_check_status()`: the box state after one free check of each job (§3.4).
  - `ogm_eqa_release_lock` → `ajax_release_lock()`: `kind` = `typos` | `notes` (else 400), per-post `edit_post` (else 403). Deletes `ogm_eqa_{kind}_lock_{id}` only while it holds the posted `check_id`, so a page frees only its own lock. Stores nothing: the run stays not-done, and with the lock gone it no longer counts as in flight, so the next check runs that part.
- `ogm_eqa_refresh_models` → `ajax_refresh_models()` (nonce `ogm_eqa_refresh_models`, cap `manage_options`), unchanged.
- **Cron:** `ogm_eqa_job_poll` → `job_poll($post_id)` (§3.5). Action Scheduler args `['post_id' => id]`, group `ogm_editorial_qa`; WP-Cron args `[id]`.
- **Admin:** `admin_page_access_denied` → `redirect_old_reports_page()` (§6); `admin_init` → `maybe_upgrade()` (also on activation).
- **Filters:** `ogm_eqa_check_limit($limit, $post_id, $user_id)` (2.0.0); `ogm_eqa_background($on, $model)`; `ogm_eqa_inline_wait($seconds, $context)` (`typos` | `notes` | `cron`); `ogm_eqa_notes_request_options`; `ogm_eqa_max_input_chars`; `ogm_eqa_effort_levels`; `ogm_eqa_model_prices`; `ogm_eqa_fallback_price`; `ogm_eqa_job_max_age($seconds, $kind, $effort)` (2.6.2, §4.9).
- **Transients:** `ogm_eqa_typos_lock_{id}` / `ogm_eqa_notes_lock_{id}` (one request per part per post; value = the check id), `ogm_eqa_fin_{md5(job id)}` (single finisher), `ogm_eqa_no_bg_{md5(model)}` (background refused; a day), `ogm_eqa_run_{md5(job id)}` (when a job was first seen running; 2 hours, deleted when the job is logged — 2.6.2), `ogm_eqa_db_retry`.
- **Localized JS (`OGM_EQA`):** `ajax_url`, `check_nonce`, `refresh_nonce`, and on Copydesk's pages the two default prompts. Assets load on Copydesk's admin pages and post-edit screens (`post.php`, `post-new.php`) only — no longer on `edit.php`.
- **Removed in 2.0.0:** hooks `ogm_eqa_scan_post` and `ogm_eqa_scan_poll` (unscheduled by the upgrade, §11) and `transition_post_status`; AJAX `ogm_eqa_rescan`, `ogm_eqa_scan_status`, `ogm_eqa_editor_notes`, `ogm_eqa_notes_status`, `ogm_eqa_clear_error`, `ogm_eqa_clear_all_errors`; the Posts-list column filters; transient `ogm_eqa_rescan_lock_{id}`.
- Cost ledger table: `{$wpdb->prefix}ogm_eqa_costs` (created via `dbDelta` in `maybe_upgrade()`, gated by option `ogm_eqa_db_version` = `DB_VERSION`; also on `register_activation_hook`). Columns: `id, created_gmt, provider, model, post_id, input_tokens, output_tokens, cost_micros, kind`. `kind` (`scan` | `notes`, default `scan`) arrived with `DB_VERSION` 2 in 1.16.0: after `dbDelta`, `maybe_upgrade()` verifies the table and column with `SHOW TABLES` / `SHOW COLUMNS` (dbDelta can report success without changing anything) and only then records the version; on failure it sets the `ogm_eqa_db_retry` transient (retry hourly) and logs under `WP_DEBUG`. Until the column is verified (`ledger_has_kind()`), rows are written without `kind` and the Costs page uses kind-less queries, so the budget cap never depends on the migration.

---

## 5b. Cost tracking & budget

- **Usage capture.** Both providers return `input_tokens` / `output_tokens` from each response's `usage`. Every billed request — a typo check (kind `scan`), a notes request (kind `notes`), a failed request that reports usage, a cancelled job that reports usage — writes one ledger row (`record_cost`). A typo check also stores its cost in `_ogm_eqa_cost_micros`; the notes record carries its own.
- **Pricing.** `model_prices()` (filter `ogm_eqa_model_prices`) maps canonical model IDs → USD per 1M `['in','out']`. `price_for()` does a **longest-prefix** match (so dated IDs like `gpt-4o-mini-2024-…` / `claude-haiku-4-5-20251001` resolve). `cost_micros()` = `round(in·inPrice + out·outPrice)` in micro-USD. The table (1.16.0) covers GPT-6, GPT-5.x, GPT-4.x, o-series, Claude 5.x and Claude 4.x at standard list prices; `-pro` models never inherit their base model's price (they fall back instead). A model with no price-table entry is charged at the conservative `fallback_price()` ($5 / $25 per 1M, filter `ogm_eqa_fallback_price`) so it still counts toward totals and the budget cap, and is marked `*` on the Costs page — which overstates spend for cheap new models until the table learns them. All costs are **estimates** from list prices.
- **Costs screen** (`page=ogm-editorial-qa-costs`, cap `manage_options`, second header tab): stat cards (month-to-date, last-30-days, "Avg / typo check" and "Typo checks (30d)" — both typo-only — plus an "Editor’s Notes (30d)" count + cost card whenever notes rows exist or notes are on), a CSS daily-spend bar chart (all requests), a by-provider·model·kind table ("Used for": "Typos & grammar" | "Editor’s Notes"; 2.6.2: it scrolls inside its card on a narrow screen, where it used to push the page 37 px wider at 390 px), and a budget-progress bar when a cap is set — all aggregated from the ledger via `$wpdb` (table name interpolated from `$wpdb->prefix`; values via `prepare()`). Rows from 1.x automatic scans stay in the totals as `scan`. Last, (2.6.2, `render_request_log()`) a **Recent AI requests** card from `ogm_eqa_request_log`: a sentence on what each column means, then a table that scrolls sideways inside its card — When (site time), Post (`#id` linked to its edit screen, then its title with tags stripped, cut at 48 characters), Part, Model · effort, Started by (display name and role, or the role alone, or —), Waited, Took (with OpenAI's own time in brackets), Tier, Output (thinking), Result (Done / Cut off / Failed / Cancelled / Stopped: too slow / Stopped: never started / Stopped: post changed / Sent again: never started / Done (sent directly) / Failed (sent directly) / Lost — the four with "never started" or "sent directly" from 2.6.3) and Fingerprint. A direct request's output has no thinking count in brackets (2.6.3); while the rescue is on, the sentence also says a request sent again is listed twice. Durations read "14 s" / "5 min 3 s" (`duration_phrase()`), unknown "—". Every value is escaped. With nothing logged: "No OpenAI requests recorded yet."
- **Budget cap.** `monthly_budget_usd` > 0 → the start request refuses the check once `month_spend_micros()` (scans + notes) reaches the cap, and each part checks again before its request. Refused checks aren't counted toward the limit.

---

## 6. Admin UI surfaces

Both admin screens share a branded header (`render_admin_header()`): an icon "mark", title + tagline, version pill, and a two-tab nav (**Settings** / **Costs**), styled with the Orchard Grove Media design system in `ogm-eqa-admin.css` (white rounded cards, green accent `#5b8c3e`, green focus rings). The CSS declares `dashicons` as a dependency. The top-level **Copydesk** menu opens Settings; both pages need `manage_options`.

1. **The Copydesk box** in the post editor — §3.1. This is where writers and editors use Copydesk.
2. **Settings** (`page=ogm-editorial-qa-settings`) — intro "Pick a provider, add your API key, and choose a model. Writers and editors click **Check this post** in the post editor to get typo and grammar fixes and Editor’s Notes." Main column, three panels (`.ogm-eqa-card` + `.ogm-eqa-card-title`):
   - **AI provider:** provider selector + per-provider `render_provider_section()` = API key (with a "Create a key" link) + model dropdown + **Refresh models** + **Effort** (help: applies to Editor's Notes; typo checks always use Low; 2.6.2: notes are stopped after 3 minutes, 5 at High, 10 at Extra high, 15 at Max, and Costs lists recent requests). Only the selected provider's rows show (`class="ogm-eqa-provider-row" data-provider="…"`, hidden server-side, toggled by `eqaSyncProvider()`); hidden rows still submit, so the other provider's key/model are kept. A note appears when a key comes from its wp-config constant. Refresh is a `type="button"` AJAX call (`ogm_eqa_refresh_models`) that fetches `/v1/models`, ranks/caps (≤ 12), caches under `ogm_eqa_models[<provider>]`, and rebuilds the dropdown in place, showing the exact error inline on failure; the key must be saved first.
   - **Copydesk box:** "Show the box on" (`post_types`), **Check limit** ("Allow up to [3] checks per post every [20] minutes.", §3.6), **Editor’s Notes** ("Include Editor’s Notes", then "Draft the paragraphs for writers to paste" — 2.1.0, renamed in 2.2.0), and the notes prompt with Reset.
   - **Advanced:** max output tokens, monthly budget, Strip HTML, and the typo & grammar prompt with Reset.
   
   Sidebar (`render_settings_sidebar()`): "At a glance" — Provider, Model, Effort (notes), API key, Limit ("3 per post / 20 min" or "None"), Editor’s Notes ("On, with drafts" / "On" / "Off"; 2.1: "On, with wording") — and a links card.
3. **Costs** — §5b.

**Removed in 2.0.0:** the Reports page (`OGM_EQA_List_Table`, `page=ogm-editorial-qa`) and its "Clear all errors" action, the Posts-list "Issues" column with its sorting and inline Rescan, the separate "Copydesk (AI Typos)" and "Copydesk — Editor’s Notes" boxes, and the "When to scan" panel. The old Reports address redirects (`redirect_old_reports_page()`, on `admin_page_access_denied` — WordPress refuses an unregistered page before `admin_init` runs) to Settings for users with `manage_options`, else to the Posts list, so bookmarks keep working.

---

## 7. Security model

- **Capabilities:** the box and its actions need per-post `edit_post` (plus nonce `ogm_eqa_check` and an enabled post type) — no broad capability, so writers can check their own drafts and editors any post they can edit (1.16.0's Rescan needed `edit_others_posts`). Settings and Costs need `manage_options`, and so, from 2.6.0, does seeing a check's estimated cost in the box (`can_see_costs()`); others see when the post was checked. The request log (2.6.2) is shown only on the Costs page; it holds post ids, user ids and roles, models and numbers — never text or a response.
- **Spend controls:** the per-post check limit (§3.6), the rule that each part runs once per counted check, and only for the post's newest check that includes it (§3.3 — calling a part directly, or replaying older check ids, can't get around the limit), the monthly budget, and reuse of an unchanged post's typo result.
- **Locks:** a page can release only a lock holding its own check id.
- **Output:** all dynamic output is escaped (`esc_html`/`esc_attr`/`esc_url`); the report is rebuilt from validated fields, never echoed raw from the model. Editor's Notes fields are validated and length-capped server-side (`build_notes`, `build_adds`) and escaped on render; suggested wording and drafts also pass `clean_wording()`'s checks, and their blanks and flagged numbers are marked only after escaping (§4.7b–c). A draft's `data-copy` attribute is escaped the same way. 2.6.0's `fix_html()` escapes each piece it takes from a report line, and a line it doesn't recognize as a whole; the pill's count is an integer.
- **What leaves the site:** password-protected posts are never sent; HTML comments and `href`/`src`/`srcset`/`data-*` values are stripped; the body is capped (`ogm_eqa_max_input_chars`). The typo check sends the cleaned TITLE/BODY plus today's date. Editor's Notes sends the same cleaned text **with quoted passages kept** and link text marked (never the URL), plus today's date. A line that is only a web address (an embed) is never sent: the typo check drops it, and Editor's Notes get only its site name (2.2.2, §4.1 step 11).
- **Secrets:** each provider's key can be kept out of the DB via its wp-config constant — when a constant is set the settings field renders empty + disabled and `sanitize_settings` refuses to persist it (preserving the stored value). Full API responses are **never** persisted; parse-failure messages are generic, with verbose detail logged only under `WP_DEBUG`.

---

## 8. Cost & performance

- One provider request per part per check: at most two per click (typos + notes), one when the typo result is reused, none when nothing changed and notes are off. Status checks on an OpenAI background job are free retrievals.
- The two parts run side by side as separate PHP requests, so the wait is the slower part, not the sum, and each direct (Claude) request gets the host's full time limit.
- Suggested wording (2.1.0) makes a notes reply about 300–500 output tokens longer — about $0.0002 more per notes request on the recommended models — and a few seconds slower. `NOTES_MAX_TOKENS` stays 4000 (a full 8-note reply with wording is about 1,200 tokens before thinking). The blanks line costs nothing: it reads the saved post, and the block-editor save refresh is a status request.
- Drafts (2.2.0): two paragraphs of 60–150 words and up to five short wordings, in place of 2.1's up to eight notes with wording — about 300–500 more output tokens per notes request, or roughly $0.0002 more at the recommended models' $0.50 per million output tokens. `NOTES_MAX_TOKENS` stays 4000 (a full reply with drafts is about 1,500 tokens before thinking). The conflict rule adds a few lines to the typo prompt's input tokens.
- BYOK: all usage bills to the site owner's account with the selected provider (OpenAI or Anthropic).

---

## 9. Known issues & roadmap

1. **`Tested up to`** header should track the current WP release.
2. **No retry on transport-level partials.** `request_json()` retries transient HTTP statuses and transport failures, but a 200 with a truncated/garbled body is a parse error (stored; the writer clicks again).
3. **The limit and the run-once rule are get-then-set** (§3.2, §3.3): two tabs clicked in the same instant can get one extra check. Accepted.
4. **A host kill (502) still counts the check** — the provider may have billed for it.
5. **Suggested wording (2.1.0):** names aren't checked by code — only numbers are (§4.7b); a name or place that isn't in the story is held back by the prompt rule alone. Spelled-out numbers ("five", "a dozen") aren't checked. The ranking is the model's judgment; the prompt makes it explicit, but it can still be wrong. Copy is plain text.
6. **The blanks line** reads the saved post and only finds blanks still written `[TK` — a writer who edits one to `[amount]` isn't warned. In the classic editor it updates when the page reloads after a save; in the block editor, after each save.
7. **Switching provider mid-job (2.1.1 review, left as is):** an OpenAI typo job still running when the admin switches to Anthropic isn't claimed by the next check (it looks for jobs of the current provider); it finishes or times out on its own, and its usage may go unrecorded. Rare, and switching providers is an admin action.
8. **The cut-off settle (§3.4) is a judgment from outside:** a request whose lock expired (`part_lock_ttl()`: the request's own time limit plus 30 s) while PHP was still working is shown as cut off; if it then finishes, its result replaces the error, but the writer may already have clicked again (and spent a check).
9. **Drafts (2.2.0):** only numbers are checked by code. Names, places, titles and other background in a draft come from the model and are held back on recent facts by the prompt alone, so the disclaimer tells the writer to check every fact; spelled-out numbers ("five", "a dozen") aren't flagged, and a number the story happens to contain isn't flagged even when the draft uses it for something else.
10. **A customized notes prompt (2.2.0)** is kept as written. The schema still asks for paragraphs to add, but a prompt written for 2.1 doesn't describe them, so expect few or none until the admin resets it (Settings → Reset to default) or adds them.
11. **Conflict findings (2.2.0)** need both versions verbatim in the text, so a contradiction between differently worded facts ("two years ago" vs "in 2019") isn't reported.
12. **Draft rules are prompt rules (2.2.1):** "be specific" and "add facts, not caveats" steer the model; code doesn't check for vague phrases or hedging sentences (a phrase list would never be complete, and would drop good drafts). The writer edits every draft anyway.
13. **Tie to the news, no private details (2.2.2)** are rules in the editable notes prompt: code doesn't check for them, and a site with an edited notes prompt doesn't get them until it adds them or resets.
14. **Embeds (2.2.2)** are found by their line, after tags are stripped. With Strip HTML off, an address whose tags share its line (`<p>https://…</p>`) isn't matched and is sent as before; an address typed inside a sentence is always sent as text, so the typo check can still see it.
15. **First-person pieces (2.2.3)** are the model's call: nothing in code detects a guest post, so a draft in the author's voice can still get through (the writer edits every draft), and a staff column written in the first person also gets no drafts. The no-voice rule is in the fixed drafts block; the ask-the-author rule is in the editable notes prompt, so an edited prompt doesn't get it (§9 item 13).
16. **Real-word slips (2.3.0)** are a prompt rule. A slip that still makes sense as written ("the farm was sold" when the writer meant "the firm") is left alone on purpose, so it is missed; a word that only looks wrong out of context could still be flagged, and the writer judges each finding. A site with an edited typo prompt doesn't get the rule until it resets the prompt or adds the line.
17. **Paragraphs to add without drafts (2.3.0):** in staging tests, the GPT-6 models drafted every paragraph to add, while an older OpenAI model and both Claude models tested returned none. `data-no-draft` now says whether the model sent nothing (`empty`) or a rule dropped what it sent; the cause on those models isn't known yet.
18. **Complete drafts only (2.4.0) means fewer drafts.** Anything worth adding that needs new reporting (a response, a figure, who is doing something now) comes as a suggestion without a draft; drafts lean toward background the AI is sure of. Code catches placeholders, not guesses: a model that ignores the rule and invents a fact in full sentences gets through, so the disclaimer ("check every fact before you publish") and the number highlighting still carry that. On a made-up test story every draft can vanish, because nothing there is settled background. (2.5.0 writes every paragraph again — around a missing fact, not with it; item 19.)
19. **Plain drafts (2.5.0) are prompt rules.** The reading level, the sentence lengths, "always write it" and "a new fact only when you are sure" steer the model; code checks only what it checked before (length, endings, quotes, contact claims, placeholders) and highlights numbers. A model that still sends no draft leaves the paragraph without one (`data-no-draft="empty"`). A paragraph that mostly retells the story is allowed on purpose: the newsroom asked for filler that moves the story along. An editor who wants fewer can set 1. (2.5.1: but not one that restates the paragraph it follows, item 23.)
20. **"Return exactly N" is a prompt line (2.5.0):** a model can return fewer paragraphs (shown as they come) or more (code keeps the first N).
21. **utf8mb3 tables (2.5.0)** are handled for what Copydesk stores; the site's tables aren't changed, and other plugins storing such text there can still lose it silently. Converting the tables to utf8mb4 is the real fix, and the host's or admin's call. Checks that failed this way before 2.5.0 were billed but never recorded in the ledger.
22. **A 2.4 edited notes prompt (2.5.0)** gets the count line and drafts block (fixed) but keeps its own description of the paragraphs to add; reset it to get 2.5's.
23. **"Never restate" (2.5.1) is a prompt rule.** Code doesn't compare a draft with the paragraphs around it, so a model can still repeat one; the writer simply doesn't paste it. An edited 2.5.0 notes prompt keeps its own "can simply retell" wording, but the fixed drafts block's never-repeat rule still reaches the model.
24. **Story order is applied after the cap (2.5.1).** The model's ranking decides which paragraphs survive when it returns more than asked; the box then shows them by position. Which one the model thought best is no longer visible.
25. **Placement is a prompt rule (2.5.2), and the paragraphs lean toward background.** Code doesn't know which paragraph quotes whom, so a model can still put a paragraph between a speaker's words and the quote; the label says where it goes, and the writer pastes it after the quote. In the 2.5.1 staging test, seven of eight paragraphs explained something (a term, a law, a group) rather than summing up or saying what comes next. That is accepted: background is accurate, safe filler. If editors want the other kind, the way is a setting (Background / Story flow), not more prompt rounds.
26. **The quieter box (2.6.0) reads two line formats.** A report line is laid out as wrong → right, or as a conflict, only when it matches the 2.x format exactly; anything else (a report stored by an older version) shows as written, one per line — nothing is lost, it just looks plainer. 2.6.1: a line in the 2.x format that splits two ways — the quoted words themselves contain `' to '` (or `' doesn't match '`), counted with overlaps — also shows as written: the report quotes the words as they are, so there's no telling which split the model meant, and the wrong one would show the wrong words as the fix. Estimated costs in the box are for admins only; editors and writers see when the post was checked, and the Costs page is unchanged.
27. **Why one user's notes stall is unknown (2.6.2).** On one site, notes started by an editor stalled at OpenAI while an administrator's finished in seconds; the request log records enough to compare the two (§4.9). A notes request at Medium that's stopped at 3 minutes may be one that would have finished at 4 — the writer clicks again; a site can raise the limit with `ogm_eqa_job_max_age`. A stopped job's cost is recorded only when OpenAI's cancel reply carries its usage; a cancel that returns before OpenAI has counted it records nothing (seen once on the live site: the stalled request above, 9,303 tokens, missing from Costs).

**Considered for 2.6.2 and left out:** a lower thinking allowance for notes (the stalled request wrote about 10 tokens a second — the time limit stops it sooner than any token cap would, and a lower cap cuts off normal notes at higher Effort); a Settings field for the cutoff (a filter is enough until a site needs it; the defaults follow Effort); logging Anthropic's direct requests (they can't stall in a queue the page waits on: the request itself times out); one more status check after a cancel to fetch usage the cancel reply lacked (OpenAI may not have counted it yet either — to revisit with the log's data).

28. **A request sent again must fit the host's limit (2.6.3).** The direct request made after 30 s in OpenAI's queue runs inside a status check, so on a host that stops PHP at ~40 s, a slow one (a notes request at High, or OpenAI slow that day) is cut off: the part keeps showing as running until its lock expires (up to about 2 minutes for notes at Medium), then the box says the server may have cut the request off and the writer checks again. A job that would have started at 31 s is cancelled anyway; a cancelled job that never started isn't billed, and one that had just started bills only what it used. A cancel with no reply may leave the job running at OpenAI, unrecorded.

**Considered for 2.6.3 and left out:** paying for OpenAI's priority tier (costs more, and nothing confirms it skips the background queue); starting each request directly and only falling back to background mode (the reason for background mode — hosts that stop requests at ~40 s — hasn't gone away); sending again more than once (a second queued job would wait as long as the first; the direct request doesn't queue); a Settings field for the wait (a filter is enough, as for the cutoff); both parts' direct requests in one status check (together they could pass a host's limit — one per check, 3 s apart, costs the notes a few seconds).

**Considered for 2.1 and left out:** a setting to keep story order (importance order suits a list of eight, and every note keeps its ¶ label); a "Conflict" note type for contradictions (the ranking puts them first as Verify notes — revisit if they get buried); an "Insert" button that places wording after ¶n (each editor needs its own code; Copy works in both); editable wording rules (the blank, quote and contact rules are safety rules — the voice guidance could become editable later); wording on verify and source notes (tasks, not text).

**Considered for 2.6.1 and left out:** storing each fix's wrong and right words as fields beside the report (sturdier than reading the line back, but a change to the stored format that reuse, the stale check and the older-format fallback all read — and the two-way line is rare). Refuted in the review: an address-only line that is a link (Editor's Notes see it as ⟦link text⟧, the text readers see) or that shares its line with tags when Strip HTML is off — both already accepted in item 14; and the monthly budget amount in the "budget … has been reached" message that writers can see — unchanged since 2.0, and the site's cap rather than a check's cost (its "Raise it in Copydesk → Settings" is advice a writer can't follow — a wording point for another release).

**Considered for 2.6.0 and left out:** a setting to switch back to the old look (one look is simpler to test and support); hiding the cost from everyone (admins tune the model and Effort by it); an icon on the reminder lines (the words say it, and the icon added a box's worth of weight); colour alone for wrong and right (struck through and bold carry it for anyone who can't tell red from green).

**Considered for 2.5.2 and left out:** a code check for placement (telling which paragraph quotes whom means guessing at attribution, and a wrong guess would move a well-placed paragraph); another prompt round for more summaries and fewer explainers (§9 item 25); a rule against tangents (one draft in eight drifted to a related topic between two paragraphs on another — too rare and too fuzzy to state).

**Considered for 2.5.1 and left out:** a code check for a draft that overlaps the paragraph it follows (word-overlap heuristics misfire on summaries, which are wanted, and can't be tuned against two test stories); sorting stored records when they're shown (the post's next check sorts them); a setting for importance order (the box always shows where each one goes; story order suits pasting).

**Considered for 2.5.0 and left out:** converting the site's tables to utf8mb4 from the plugin (a schema change on WordPress's own tables is the host's or admin's call); stripping emoji from what's sent (the model should read the post as written); drafting the smaller notes too (the newsroom asked for paragraphs; notes are pointers, and fewer drafts to read keeps the box quick); a reading-level setting (one plain style is simpler to test, and the writer edits after pasting); more than three paragraphs (three already doubles a short story).

**Considered for 2.4.0 and left out:** letting the AI fill in the missing facts (it would invent them — a made-up office or response reads as fact once pasted); a setting to keep 2.3's blanks (one behavior is simpler to explain and test; the blanks line still serves writers who use TK themselves); rescuing a draft by deleting the sentence with the blank (the rest may not stand alone, and the writer never sees what was cut).

**Considered for 2.3.0 and left out:** a separate model for the typo check and for Editor's Notes (the missed slip was the prompt's gap, not the model's: with the rule, the cheaper models caught every planted real-word slip too); an Effort setting for the typo check (the one catch ran at the same Low effort as the misses, and more effort makes every writer wait; the rule works at Low); showing writers why a draft is missing (they can't act on "blanks" or "bracket"; the attribute is for whoever tunes the prompt).

**Considered for 2.2.3 and left out:** detecting first-person pieces in code (counting "I" and "we" misfires on stories full of quotes, and the model reads the whole piece anyway); quotation marks around a title the story quotes, such as a song's (the no-quote rule leaves the title bare; allowing marks around any words the story quotes would let a draft repeat — and misattribute — a quotation, so the writer adds the marks).

**Considered for 2.2.0 and left out:** an "Insert" button that places the draft after ¶n (each editor needs its own code; Copy and paste works in both, and the block editor pastes two paragraphs as two blocks); dropping drafts with numbers the story doesn't have, as 2.1 did with wording (background nearly always has a year or a count, so most drafts would vanish — highlighting keeps them and points at what to check); more than two paragraphs to add (two keeps the section quick to act on; the smaller notes carry the rest); keeping Verify notes under Additional notes (they're corrections; the typo check's conflict finding covers the case that mattered).

**Considered for 2.1.1 and left out:** a setting for how many notes count as "top" (three keeps the top group short enough to act on, and the ranking makes the cut meaningful); collapsing Additional notes behind a disclosure (a click to see five notes is a click most writers won't make — the heading and hairline separate them enough). Two review findings were refuted rather than fixed: that an attached part can be counted twice (it isn't — attach never counts, and `record_check` is the only counter), and that the wording prompt lacks the blank format (it gives `[TK: what's needed]` with examples).

History: 1.4.0 added dual providers; 1.5.0 uninstall cleanup, retry/backoff and token bounds; 1.16.0 Editor's Notes, model/effort choice and OpenAI background jobs; 2.0.0 replaced the automatic scan with the Copydesk box; 2.1.0 ranked Editor's Notes with suggested wording and the blanks line; 2.1.1 the Top / Additional notes groups and the fixes from a four-lens review (replay, decimals, entities and invisibles, contact phrasings, cut-off runs, busy clicks, cancel billing, past default prompts, fresh multisite installs, network uninstall, announcements, focus, contrast); 2.2.0 paragraphs to add with full drafts, highlighted numbers, Additional notes without Verify, and the typo check's conflict finding; 2.2.1 sharper drafts (specific, no caveats, no splitting an exchange); 2.2.2 additions tied to the news, no asking for private details, and embed addresses never sent; 2.2.3 no drafts in a first-person author's voice, and short drafts instead of padding; 2.3.0 typos that spell another real word, and why a draft is missing; 2.4.0 complete drafts or none, with no blanks to fill in; 2.5.0 paragraphs to paste in plain words (1–3 per check), the smaller notes folded under More suggestions, and emoji stored safely on utf8mb3 tables; 2.5.1 paragraphs that don't repeat the one above them, shown in story order; 2.5.2 never between a speaker's words and the quote; 2.6.0 a quieter box (pills in the titles, fixes as wrong → right, flat paragraph cards, costs for admins only); 2.6.1 the fixes from a four-lens review of 2.2.0–2.6.0 (two-way fix lines shown as written, the fold kept open across a save, long addresses wrapping); 2.6.2 notes stopped after 3 minutes (longer at a higher Effort) and the Recent AI requests log on the Costs page; 2.6.3 a job OpenAI never started sent again directly after 30 seconds, and typo jobs stopped at 3 minutes.

---

## 10. File inventory

| File | Role |
|---|---|
| `copydesk.php` | All plugin logic (class, hooks, the check flow, OpenAI + Anthropic clients) |
| `uninstall.php` | Deletes options (`ogm_eqa_settings`, `ogm_eqa_models`, `ogm_eqa_db_version`, `ogm_eqa_legacy_defaults`, `ogm_eqa_version`, `ogm_eqa_notes_off_default`, 2.6.2's `ogm_eqa_request_log`), all `_ogm_eqa_*` post meta (incl. 2.0's `_typos_sig`, `_checks`, `_typos_run`, `_notes_run`, `_notes_error`, and 1.16's `_truncated_sig`), the lock (`typos_lock_`, `notes_lock_`, legacy `rescan_lock_`) / finisher / no-background / seen-running (2.6.2) / retry transients, any scheduled `ogm_eqa_job_poll` and legacy `ogm_eqa_scan_post` / `ogm_eqa_scan_poll` events (WP-Cron and Action Scheduler), and the ledger table when the plugin is deleted. On a multisite network (2.1.1) it does this on every site (`get_sites(['fields' => 'ids', 'number' => 0])` — the default caps at 100 — with `switch_to_blog()`), since WordPress runs `uninstall.php` once, in the main site's context; before 2.1.1 every other site kept its settings, API keys included |
| `ogm-eqa-admin.js` | The Copydesk box (§3.7); Settings: model refresh, effort sync, provider rows, prompt Reset buttons |
| `ogm-eqa-admin.css` | OGM design system: header/tabs/cards/sidebar, badges and pills, the Copydesk box (2.6.0's quieter layout; 2.6.1: note text, captions and Check lines wrap long words); the Costs page (2.6.2: its tables scroll inside their cards on a narrow screen) |
| `README.md` | User/installer documentation (WordPress-readme style) |
| `SPEC.md` | This document |
| `tests/` | Dev-only (excluded from the release ZIP) — §12 |

---

## 11. Upgrading from 1.x (2.0.0)

`maybe_upgrade()` (on `admin_init` and activation) also runs `maybe_upgrade_version()`: when option `ogm_eqa_version` already equals `OGM_EQA_VERSION` it returns. An install counts as existing when it has `ogm_eqa_version`, `ogm_eqa_db_version` or `ogm_eqa_settings` — the last two read with an explicit `false` default (2.1.1): `ogm_eqa_settings` is a registered setting, and `get_option()` without a default returns the registered default, so every fresh install (e.g. a new multisite subsite) looked like a 1.x upgrade and got notes off; for an existing install below 2.0.0 it runs, once:

1. **Stop the automatic scans:** unschedule every `ogm_eqa_scan_post` and `ogm_eqa_scan_poll` — Action Scheduler (`as_unschedule_all_actions($hook)`, when present) and WP-Cron (`wp_unschedule_hook`).
2. **Finish jobs that were mid-flight:** for each post with `_ogm_eqa_scan_job` or `_ogm_eqa_notes_job` (up to 100, one `$wpdb->get_col` on postmeta), schedule `ogm_eqa_job_poll`. Others finish when someone opens the post. They're finished and billed as usual; a 1.16 job record (no `sig` / `check_id`) finishes without a reuse signature.
3. **Keep notes off where nobody chose:** if the saved settings lack `notes_enabled`, set option `ogm_eqa_notes_off_default` = `'1'` (read by `settings()`; the saved settings themselves aren't rewritten, which would re-enter the sanitize callback).
4. **Leave everything else in place:** stored reports and notes show in the new box as the last check (with the stale line if the post changed); the ledger is unchanged.

Then (fresh installs too) it records `ogm_eqa_version`. A fresh install gets notes on and nothing to unschedule. Upgrading from ≤ 1.14 still requires deleting the old plugin first (folder rename, see the header).

### 11b. Upgrading from 2.0 (2.1.0)

- **No migration:** `ogm_eqa_version` moves to 2.1.0; the 1.x steps above stay gated below 2.0.0. `notes_wording` reads as on through the defaults.
- **Stored 2.0 notes** show as before — in story order, no wording — in one list marked "In story order." (2.1.1; 2.1.0 showed them without a line).
- **The next check** returns ranked notes, with wording if the setting is on. A notes job started by 2.0 and finished by 2.1 (its context has no `wording` or `title`) is stored without wording.
- **Typo reuse:** the typo prompt changed (§4.6), so on a site using the default prompt each unchanged post's first typo check after upgrading runs once instead of reusing.

### 11c. Upgrading from 2.1.0 (2.1.1)

- **No migration;** `ogm_eqa_version` moves to 2.1.1. Stored 2.1.0 notes (ranked) show in the new groups at once; stored 2.0 notes get the "In story order." line.
- **Suggested wording stored by 2.1.0** isn't re-checked against the stricter rules; it's replaced on the post's next check.
- **Typo reuse:** unchanged on sites using the current default. A site frozen on a pre-1.16 or 2.0.0 default copy now follows the current default (§4.6), so each unchanged post's first typo check runs once instead of reusing.
- **Check ids:** a check started before the upgrade keeps working; the newest-check rule (§3.3) applies from the first click after.

### 11d. Upgrading from 2.1 (2.2.0)

- **No migration;** `ogm_eqa_version` moves to 2.2.0. `notes_wording` keeps its value; its label is now "Draft the paragraphs for writers to paste".
- **Stored 2.1 notes** show as they did: the top three under the section title (now "Editor's Notes"), the rest under Additional notes. 2.0 records keep "In story order."
- **A notes job 2.1 started** and 2.2 finishes (no `layout` in its context) is finished under 2.1's rules — Verify kept, up to 8 notes, the strict number check, no paragraphs to add — and shows as a 2.1 record. The next check returns the new layout.
- **Typo reuse:** the typo prompt changed (§4.6, conflict), so on a site using the default prompt each unchanged post's first typo check after upgrading runs once instead of reusing.
- **Past defaults:** a site that saved Settings on 2.1 stored 2.1's default prompts (typo and notes); they now count as the default, so the new prompts apply. An edited notes prompt is kept (§9).

### 11e. Upgrading from 2.2.0 (2.2.1)

- **No migration;** `ogm_eqa_version` moves to 2.2.1. Stored notes show as they are; the next check uses the new rules.
- **Typo reuse unchanged:** the typo prompt didn't change, so unchanged posts keep reusing their typo result.
- **Notes prompt:** a site whose saved notes prompt is a copy of 2.2.0's default follows the new default (`PAST_DEFAULT_PROMPTS`). An edited notes prompt is kept; the drafts rules apply anyway, since the drafts block isn't editable — only the placement rule lives in the editable prompt.

### 11f. Upgrading from 2.2.1 (2.2.2)

- **No migration;** `ogm_eqa_version` moves to 2.2.2. Stored notes show as they are; the next check uses the new rules.
- **Posts with an embed line** (a line that is only a web address): their prepared text changes, so their stored typo result and notes show "The post has changed since…" once, and the next check runs the typo check instead of reusing it. Other posts reuse as before.
- **Notes prompt:** a site whose saved notes prompt is a copy of 2.2.1's default follows the new default (`PAST_DEFAULT_PROMPTS`). An edited notes prompt is kept and doesn't get the two new rules (§9). The embed rule is code, so it applies either way.

### 11g. Upgrading from 2.2.2 (2.2.3)

- **No migration;** `ogm_eqa_version` moves to 2.2.3. Stored notes show as they are; the next check uses the new rules.
- **Typo reuse unchanged:** neither the typo prompt nor text prep changed.
- **Notes prompt:** a site whose saved notes prompt is a copy of 2.2.2's default follows the new default (`PAST_DEFAULT_PROMPTS`). An edited notes prompt is kept and doesn't get the ask-the-author rule; the drafts rules and the lower floor apply either way.

### 11h. Upgrading from 2.2.3 (2.3.0)

- **No migration;** `ogm_eqa_version` moves to 2.3.0. Stored results show as they are; stored notes have no `nodraft` until their next check.
- **Typo reuse:** on a site using the default typo prompt (or a saved copy of a past default), the prompt changed, so each post's next check runs the typo check once instead of reusing its stored result (§4.2). A site with an edited typo prompt reuses as before.
- **Typo prompt:** a site whose saved typo prompt is a copy of 2.2.x's default follows the new default (`PAST_DEFAULT_PROMPTS`). An edited typo prompt is kept and doesn't get the real-word rule; click **Reset to default** (Settings → Advanced) to get it, then re-add any site rules.

### 11i. Upgrading from 2.3.0 (2.4.0)

- **No migration;** `ogm_eqa_version` moves to 2.4.0. Stored notes show as they are, blanks included (marked as before), until the post's next check.
- **Typo reuse unchanged:** neither the typo prompt nor text prep changed.
- **Prompts:** the change is in the fixed drafts block and in code, so it applies whether or not the notes prompt was edited. No `PAST_DEFAULT_PROMPTS` change.

### 11j. Upgrading from 2.4 (2.5.0)

- **No migration;** `ogm_eqa_version` moves to 2.5.0. `notes_adds` reads as 2 through the defaults. `notes_wording` keeps its value; its label is now "Write the paragraphs out, ready to paste".
- **Stored notes** show as they are, except that the notes of a 2.2–2.4 record now fold under More suggestions. Notes 2.2–2.4 drafted keep their wording and Copy until the post's next check.
- **A notes job 2.4 started** and 2.5 finishes (no `style` in its context) finishes as 2.4 did: notes keep their wording, at most two paragraphs to add.
- **Typo reuse unchanged:** neither the typo prompt nor text prep changed. A report or error is stored with entities only when it has a character outside the BMP; reuse compares the signature, not the text.
- **Notes prompt:** a site whose saved notes prompt is a copy of 2.2.3–2.4's default follows the new default (`PAST_DEFAULT_PROMPTS`). An edited notes prompt is kept: it gets the count line and the drafts block, but not the new description of the paragraphs (§9 item 22).
- **utf8mb3 sites:** stories with emoji check normally from the first click; nothing to do.

### 11k. Upgrading from 2.5.0 (2.5.1)

- **No migration;** `ogm_eqa_version` moves to 2.5.1. Stored notes show as they are, in their stored order, until the post's next check.
- **Typo reuse unchanged:** neither the typo prompt nor text prep changed.
- **Notes prompt:** a site whose saved notes prompt is a copy of 2.5.0's default follows the new default (`PAST_DEFAULT_PROMPTS`). An edited prompt is kept and still gets the drafts block's new rules (§9 item 23).
- **A notes job 2.5.0 started** and 2.5.1 finishes is sorted into story order like any other.

### 11l. Upgrading from 2.5.1 (2.5.2)

- **No migration;** `ogm_eqa_version` moves to 2.5.2. Stored notes show as they are.
- **Typo reuse unchanged:** neither the typo prompt nor text prep changed.
- **Notes prompt:** a site whose saved notes prompt is a copy of 2.5.1's default follows the new default (`PAST_DEFAULT_PROMPTS`). An edited prompt is kept as written and doesn't get the speaker rule, which is part of the editable prompt (as the exchange rule is); reset it, or add the line, to get it.
- **A notes job 2.5.1 started** and 2.5.2 finishes keeps the prompt it was sent with.

### 11p. Upgrading from 2.6.2 (2.6.3)

- **No migration;** `ogm_eqa_version` moves to 2.6.3. Nothing new is stored: a request sent again uses the existing locks, run meta and request log.
- **A job already running** when the site upgrades gets the new rules at its next check: a typo job started more than 3 minutes earlier is stopped then, and one still queued after 30 seconds is sent again.
- **No prompt or text-prep change:** an unchanged post still reuses its typo result, and no default prompt moves.
- **The asset version changes,** so a reload gets the script's 60-second status checks.

**Upgrade notice (README, 2.6.3):** A request OpenAI leaves waiting in its queue is sent again the ordinary way after 30 seconds, and typo checks stop after 3 minutes.

### 11o. Upgrading from 2.6.1 (2.6.2)

- **No migration;** `ogm_eqa_version` moves to 2.6.2. New: option `ogm_eqa_request_log` (created by the first finished request) and the `ogm_eqa_run_` transients.
- **A notes job already running** when the site upgrades gets the new cutoff at its next check: one started more than 3 minutes earlier at Medium is stopped then. It has no `by` / `uid` / `fp`, so its log entry shows — for those.
- **No prompt or text-prep change:** an unchanged post still reuses its typo result, and no default prompt moves.
- **The asset version changes,** so a reload gets the styles for the new table.

**Upgrade notice (README, 2.6.2):** Editor's Notes that are still running after 3 minutes are stopped (longer at a higher Effort), and the Costs page lists recent AI requests so you can see why one was slow.

### 11n. Upgrading from 2.6.0 (2.6.1)

- **No migration;** `ogm_eqa_version` moves to 2.6.1. Nothing stored changes.
- **No prompt or text-prep change:** an unchanged post still reuses its typo result.
- **A stored report line that splits two ways** shows as written from the next page load (§9 item 26).
- **The asset version changes,** so a reload gets the new script (the fold kept open across a save) and styles (long words wrap).

**Upgrade notice (README, 2.6.1):** Fixes from a review: a typo fix that could be read two ways is shown as written, saving no longer closes More suggestions, and long web addresses wrap in the sidebar.

### 11m. Upgrading from 2.5.2 (2.6.0)

- **No migration;** `ogm_eqa_version` moves to 2.6.0. Nothing stored changes: stored reports and notes show in the new look on the next page load.
- **No prompt or text-prep change:** an unchanged post still reuses its typo result, and no default prompt moves.
- **Reports stored in an older format** show as written, one line each (§9 item 26).
- **Costs:** writers and editors no longer see them in the box; admins (`manage_options`) do, and the Costs page is unchanged.
- **A page left open across the upgrade** shows results without the pill until it's reloaded (its old script doesn't know the title slot); the asset version changes, so the reload gets the new script and styles.

**Upgrade notice (README, 2.6.0):** A quieter Copydesk box: each section's status sits in its title, fixes read as wrong → right, paragraph cards are flatter with Copy at the top, and estimated costs show only to admins.

**Upgrade notice (README, 2.5.2):** A paragraph to add no longer goes between what someone said and their quote in the next paragraph; it goes after the quote.

**Upgrade notice (README, 2.5.1):** Drafted paragraphs no longer repeat the paragraph above them or end on an empty sentence, and the paragraphs to add are listed in story order, so you can paste them top to bottom.

**Upgrade notice (README, 2.5.0):** Editor's Notes now write two paragraphs (or one, or three — Settings) in plain words, ready to paste after the paragraph each names, and fold the smaller suggestions under More suggestions. Also fixes checks that always ended "the server may have cut the request off" on stories with an emoji, on sites whose database can't store emoji.

**Upgrade notice (README, 2.4.0):** Drafts are now complete sentences and paragraphs to copy, adjust and paste — no more [TK: …] blanks to fill in. A suggestion that would need facts the story doesn't have comes without a draft.

**Upgrade notice (README, 2.3.0):** The typo check now catches a typo that spells another real word ("form the start" for "from the start"). If you edited the typo prompt, reset it to get the new rule. Each post's next check re-runs the typo check once.

**Upgrade notice (README, 2.2.3):** Guest posts and other first-person pieces get things to ask the author instead of drafts in the author's voice, and a draft whose facts would mostly be blanks is now a sentence or two instead of a padded paragraph.

**Upgrade notice (README, 2.2.2):** Paragraphs to add stay tied to the story's news (no textbook explainers of well-known jobs), notes no longer ask for private medical or family details, and a line that is only a web address (an embed) is no longer sent: the typo check skips it and Editor's Notes see only which site it's from.

**Upgrade notice (README, 2.2.1):** Sharper drafted paragraphs: specific facts (or a [TK: …] blank) instead of vague references, no caveats about what the story's sources haven't shown, and never placed inside a quoted exchange.

**Upgrade notice (README, 2.2.0):** Editor's Notes now suggest up to two paragraphs the story could easily add, written out in full for the writer to edit and paste, plus up to five smaller notes. Notes no longer point out errors; the typo check now flags a story that contradicts itself. If you edited the Editor's Notes prompt, reset it to get paragraph suggestions.

**Upgrade notice (README, 2.1.1):** Editor's Notes now show the top three under Top Editor's Notes and the rest under Additional notes. Also fixes from a full review: the check limit can't be sidestepped, suggested wording is checked more strictly, a request the server cut off shows as an error, and screen-reader and keyboard improvements.

**Upgrade notice (README, 2.1.0):** Editor's Notes now come most important first, and can include suggested wording to paste. Facts the story doesn't have are left as [TK: …] blanks, and the box warns while any are left in the saved post. Turn wording off in Settings → Copydesk box.

**Upgrade notice (README, 2.0.0):** automatic scans, the Reports page and the Issues column are gone; writers and editors click **Check this post** in the editor. Editor's Notes stays off unless it was turned on — enable it in Settings. The check limit defaults to 3 per post per 20 minutes. Effort now applies to Editor's Notes only.

---

## 12. Testing

- **Unit:** `bash tests/run.sh` runs every suite (WP stubbed in `tests/bootstrap.php`; `CD_SRC=<file>` loads a mutated copy for mutation testing):
  - `check_test.php` — the check flow: auth, preflight refusals (not counted), reuse / attach / run / off / short decisions and the signature's inputs, the limit (at N, window expiry, retry time, a lowered limit, per post, the filter, 0 = none), counting and trimming, check-id expiry / ownership / run-once, the status reply, the prompt's grammar scope and names rule, `grammar` in both schemas, the date line outside the hash, settings sanitizing, the menu and the Reports redirect, removed actions, the upgrade (WP-Cron), uninstall keys.
  - `background_test.php` / `background_as_test.php` — §4.9 and §3.5: job start, attach, cancel, finish-once, lost / failed / too-old jobs, background refusal, lock release, the backstop under WP-Cron and Action Scheduler, and the upgrade's Action Scheduler unscheduling. 2.6.2: the cancel reply's status, tier and thinking tokens (none counted while still in progress); the notes cutoff — Auto runs at Medium, running at 170 s and stopped at 181 s with "3 minutes", High / Extra high / Max running just under 5 / 10 / 15 minutes and stopped just over, a typo job still running at 170 s and stopped at 181 s with "a faster model" (2.6.3; 10 and 15 minutes before), the filter raising it and clamped to 1–60 minutes; the job's origin (role, user id, the fingerprint equal to the SHA-256 of the body sent, the same for an editor's check of the same post), seen running from an in-progress start reply before any check, not marked while queued, marked when a check finds it running without touching the job's meta; log entries for a completed job (tier, tokens, OpenAI's time, took and waited), a queued-then-running one (waited 40 s), one never seen running (waited unknown), stopped (from the cancel reply: tier `auto`, 9,303 thinking tokens), lost, replaced (notes and typos), and a typo job; no story text or output in the log; newest first, 50 kept, a damaged option replaced; the Costs page table (escaped and stripped title, display name with role, durations, OpenAI's time in brackets, output with thinking, results, fingerprints, links, an empty log), the whole Costs page with the table after the spend tables, and an editor refused it; uninstall removes the option and transients. 24 mutants, all caught. 2.6.3 (sent again when never started): a typo job queued 31 s cancelled then sent directly with exactly the job's body and a 45 s timeout; while it's out, the job claimed, the run open, the box showing it running and the lock holding the check id for 86 s; the reply guarded and stored with the job's hash and signature, the run closed, the lock freed, billed once, logged as `direct` (same fingerprint, no thinking count) after `resent`; left queued at 28 s, left alone once running, sent at exactly 30 s; notes the same (Medium 90 s, High 120 s; the cancel's usage billed as notes; wording off sent the same; a filter's 300 s notes timeout not used); both parts queued → typos at one status check, notes at the next; the backstop too; left alone while a new check holds the lock, or when another request took the job; a cancel reply already completed → collected and kept, billed once, not sent again; not sent for a post made password-protected or a spent budget (typos and notes, saying why); a failed direct request (one quick retry) shown and logged as `direct_error`, lock freed; a later check attached to the job still sees it running; a job with no check id gets a fresh token and its run closes without a cut-off error; the rescue off (filter 0, per kind) → "never started" at 3 minutes with no settings advice, logged `unstarted`; the filter's 10 s floor and 30 s default; notes still working keep the Effort advice; the Costs page's four new results, a direct reply's output without a thinking count, and the sentence on paired rows (absent with the rescue off). 47 mutants, all caught. `admin_js_test.js` (2.6.3): status checks wait 60 s; a 502 on a status check is repeated and frees no lock.
  - `notes_test.php` (§4.7, the box rendering, notes errors, the model's order kept), `wording_test.php` (2.1.0, §4.7b: the prompt and schema with wording on and off, a custom prompt still getting the block, one case per `clean_wording()` rule plus the keep cases, escaping, the order line, a 2.0 record, a pre-2.1 job, leftover blanks in the box and the start/status replies, the typo prompt's TK line, the setting and the sidebar), `effort_test.php` (§4.8; typo checks always Auto), `hardening_test.php` (1.16.0 review fixes, truncation, part locks), `prep_test.php` (text prep pinned byte-for-byte to `fixtures/prep_baseline.json`), `review_test.php` (2.1.1: one case or more per review finding — two-check replay and two tabs, decimals, entities and invisible characters, quote marks, each new contact phrasing and the phrasings that must stay, the cut-off settle and a late result, busy attach not counted, cancel billing, a registered default on a fresh install, the old defaults from `fixtures/typo-prompt-1.x.txt` / `typo-prompt-2.0.txt` with CRLF, limit rounding, network uninstall, the Top / Additional groups).
  - `grow_test.php` (2.2.0, §4.7c and §4.6's conflict): the prompt and drafts block, the two-list schema with drafts on and off, drafts kept and dropped by each rule (paragraph count and endings, length, blanks, words, quotes, contact claims), number flags, the paragraphs-to-add cap, dedup and out-of-range paragraph, 2.2 notes (no Verify, cap 5, flags), a job 2.2 started vs one 2.1 started, `part_state()`'s `adds`, the rendering (groups, labels, `data-copy`, a flag never marked inside an entity), the conflict line, its verbatim guard and dedup, and the past-default prompts from `fixtures/typo-prompt-2.1.txt`, `notes-prompt-2.1.txt`, `notes-prompt-1.16.txt` and (2.2.1) `notes-prompt-2.2.txt` (CRLF); 2.2.1: the be-specific, facts-not-caveats and exchange rules (each mutation-checked); 2.2.2: the tie-to-news and private-details rules and their places, `notes-prompt-2.2.1.txt`, and embed lines — dropped from the typo text (CRLF, NBSP padding, a block-editor embed wrapper, an upper-case address), the site name for notes (lowercased, `www.` removed, no path or query), a line with other words and an address inside a sentence left alone (each mutation-checked); 2.2.3: the ask-the-author, short-draft, never-pad and no-voice rules and their places, `notes-prompt-2.2.2.txt`, and the floor at 10 words outside blanks — 9 dropped, 10 kept, a one-sentence draft around four blanks kept, blanks never counted as words (each mutation-checked); 2.3.0: the real-word rule's text and place, no example taken from a tested story, `typo-prompt-2.2.txt` (a saved copy follows the new default; an edited copy stays as written), each `clean_wording()` reason code (and `''` for a kept draft), `nodraft` stored only for a draft that was asked for and dropped (never on a kept draft, a source note, or with drafts off), a blank label over 60 characters through a whole notes run to `data-no-draft="bracket"` with the dropped text never shown, and the attribute withheld for an unknown or non-string code or an item with its draft (25 mutants, each caught); 2.4.0: the complete-or-empty rule and its place, no blanks offered anywhere in the drafts block, a draft dropped with `placeholder` for each placeholder form (a blank, a bare or lower-case `[TK]`, "TK:" without brackets, underscores, a blank in a second paragraph) and kept with "TKO" and single underscores, a 2.2 note's wording dropped the same way, a job 2.1 started still keeping its blanks, a stored pre-2.4 draft still rendering its blank marked (11 mutants, each caught; the 25 from 2.3.0 rerun and still caught).
  - `plain_test.php` (2.5.0, §4.7d–e): the setting (default, the clamp on save, the sidebar labels, the Settings page select showing the saved count), the count through the request, context and prompt (direct and background) and the cap at 1 and 3, notes never drafted in a 2.5 job while a 2.4 job keeps its notes' wording, the fold only with both lists, the empty Check line hidden, the empty state, `storable()` / `restored()` (each character outside the BMP, flags, nested arrays, keys and non-strings kept, only the exact entity form restored, past U+10FFFF and invalid UTF-8 left alone), and — with the bootstrap's `cd_meta_utf8mb3` flag, which refuses a 4-byte character as a utf8mb3 table does — a story with an emoji tweet whose notes job and record are stored and shown with the emoji (text and `data-copy`), and a typo job and report likewise; with `cd_meta_refuse_keys` / `cd_meta_refuse_all`, a notes or typo job the database refuses stopped (cancel sent, usage in the ledger) and `STORE_FAILED` shown, and finished notes it refuses reported. 48 mutants: 47 caught; the one left (dropping the restore on the typo box's own read of the report) is equivalent — that copy is only compared with the clean text, and the list renders from a restored read. 2.5.0 also updated the prompt, count-line, sidebar, empty-state and announcement expectations in `grow_test.php`, `notes_test.php`, `wording_test.php`, `background_test.php` and `admin_js_test.js`, and added `fixtures/notes-prompt-2.2.3.txt` (CRLF).
  - `story_order_test.php` (2.5.1, §4.7f): the prompt's new rules (no "can simply retell", never restate, what happens next, different kinds) and the drafts block's two (never repeat the paragraphs around it; every sentence counts), both sent and kept with an edited prompt; 2.5.0's default prompt (CRLF fixture) read as the default while an edited copy stays the site's own; `build_adds()` in story order with "at the end" last, the cap keeping the model's best (not the earliest), out-of-range paragraphs last in the model's order, ties stable, drafts off too; and end to end, a generated record stored and shown ¶2, ¶6, then at the end, while a stored record keeps its order. 12 mutants, 12 caught. `grow_test.php` gets the version and the prompt's new wording, and `fixtures/notes-prompt-2.5.0.txt` (CRLF) joins its past-default list.
  - `speaker_test.php` (2.5.2, §4.7f): the speaker rule's text and place (on the `paragraph` line, right after the exchange rule, once), sent with drafts on and off and not added to an edited prompt; 2.5.1's default prompt (CRLF fixture) read as the default and so given the rule, while an edited copy stays the site's own; a saved copy of the current default (CRLF) read as the default. 5 mutants (the rule dropped or weakened, the 2.5.1 hash dropped, the exchange rule dropped, the version not bumped), 5 caught. `grow_test.php` gets the version, and `fixtures/notes-prompt-2.5.1.txt` (CRLF) joins its past-default list.
  - `quiet_box_test.php` (2.6.0, §3.1 and §4.7c): the hint in the button's row (once, the shorter wording); the pill — none before the first check, Clean, "3 to fix", Error with the reason and no older fixes, none for notes, printed in the title by the box; a clean check with no second clean line and no pill in the body; the fixes as a plain list with no numbers or BODY/TITLE, wrong → right with screen-reader words, the Headline tag, the conflict line, an apostrophe inside the words, escaping, a line in another format shown as written (and escaped), a near miss left as written; the reminder as one plain line, then the footer; the cost for an admin and not for a writer, on typos and notes; the card (Copy in the top line, once and only on a drafted card; the caption, then the draft with its label for screen readers; a card without a draft at full size); `quoted_excerpt()` (a paragraph opening with a quote, straight or curly, cut or not, a quote that only ends it, plain words, trimming, notes too); and CSS asserts (no icon on the reminder, the old rule greying every list span gone, struck out and bold, an empty pill slot taking no room, Copy at the right, no grey lighter than #646970). 2.6.1: a line that splits two ways — `' to '` inside the right words, inside the wrong words, overlapping — and a mismatch line that splits two ways shown as written; ` to ` without quotes around it still parsed; end to end from `build_report_from_issues()` to the box; CSS: note text, captions and Check lines wrap long words. 49 checks; 15 mutants (2.6.0) + 4 (2.6.1), all caught. `background_test`, `check_test`, `grow_test` (version, the screen-reader label), `notes_test` and `review_test` read the pill from `badge` and the title's new slot.
  - `admin_js_test.js` — the real `ogm-eqa-admin.js` under Node with a jQuery stand-in and a fake clock (`EQA_SRC=<file>` for mutation runs): parallel parts, per-section rendering, reuse, refusals, the 429 limit line and the button turning itself back on, 502 per part, proxy timeouts → status checks, status never finishing a part whose request is open, background jobs, give-up after 200 checks, attach, pickup on load, the unsaved warning; 2.1.0: Copy via the Clipboard API, the textarea fallback (refused or missing), select-and-hint, the 2 s "Copied", the blanks reminder, the status line left alone while notes run, the blanks line from start/status replies, and the block-editor save watch (saves refresh it; autosaves don't); 2.1.1: each part's announcement, focus back to the button (or the limit line) after a check, the limit text written only on change, focus restored after the Copy fallback, and a save re-rendering the sections when idle but not while a check runs; 2.2.0: the announcement with paragraphs to add, a draft copied from `data-copy` with its paragraph break, the label restored, and the draft's message; 2.6.0: the typos pill set in its title from the reply's `badge`, a reply without one leaving the notes title alone, and a Copy in a card's top line still selecting the draft below it (2 mutants, both caught); 2.6.1: a save re-render keeping an open fold open and focus on the same control (its summary, or a Copy button), a closed fold closed, and focus outside the box left alone (4 mutants, all caught).
- **End to end** (`tests/e2e/`, macOS with Local installed): `setup.sh <dir> [port]` builds a throwaway WordPress + MySQL 8.4 from Local's binaries with the fake-provider mu-plugin (answers both providers and the model lists; logs each call to `wp-content/cd-e2e-calls.jsonl` under a lock; background jobs with a set delay; modes `ok | none | truncate | error | slow | nobg | kill`, per part via `cd_e2e_mode_scan` / `cd_e2e_mode_notes`; per-part reply delays; scripted typo issues; 2.6.3: `cd_e2e_bg_queued` keeps every job queued, and `cd_e2e_queue_wait` sets `ogm_eqa_queue_max_wait`). `FROM_ZIP=<1.16 zip>` starts the site on 1.16 and `from-116.sh` puts it in a live 1.16 site's state (a scheduled automatic scan, a background scan still running) before swapping to this repo. Serve with `PHP_CLI_SERVER_WORKERS=4 php -S … tests/e2e/router.php` (workers, so the two parts really run in parallel), then `node tests/e2e/check.mjs <dir> <url>` drives the box in headless Chrome (Playwright's headless shell): the upgrade, the redirect and menu, notes off, reuse, Settings, OpenAI background parts, the limit with a 1-minute window, Claude direct parts in parallel, 502 kills per part, 2.1.0's ranked notes and suggested wording (the fake provider adds wording when the schema asks, including a verify note's and one with a number not in the story, which must both be dropped), Copy onto the real clipboard, a pasted blank saved in the block editor showing the blanks line without a reload, wording off, and `debug.log`; 2.1.1: the Top / Additional groups (3 + 3 of six notes), the announcements as a hidden live region, and a keyboard check (Enter on the button, focus back on it when the check ends); 2.2.0: the fake provider answers the two-list schema (three paragraphs to add, so the cap shows; one draft of two paragraphs with a number not in the story and two blanks), two paragraphs to add then five notes under Additional notes (Verify dropped), the flagged numbers and hint lines, a draft copied with its paragraph break onto the real clipboard and pasted into the block editor (`wp.blocks.pasteHandler`) as two paragraph blocks whose blanks the blanks line then lists, drafts off (no drafts, the same groups), and the typo check's conflict line; 2.4.0: a draft and a note's wording that arrive with a blank are dropped (`data-no-draft="placeholder"`, the items kept), no blank anywhere in the notes, Copy says "Copied." with no blanks reminder (a draft: "Copied. Edit it and check every fact before you publish."), a writer's own blanks still show the blanks line after a save, and a pasted draft leaves it hidden; 2.5.0: the fake provider drafts a list only when its schema asks and logs the count line; the Paragraphs to add select (2 by default, 1–3), "Return exactly 2 items in add", notes not drafted (no wording, no Copy), the fold ("More suggestions (5)", closed, opened by a click), Copy on a draft, the sidebar labels, three paragraphs when set to 3 (2.5.1: shown ¶2, ¶3, then at the end, though the model sent ¶2, end, ¶3; the never-restate rule sent with drafts on and off, the every-sentence rule only with drafts on; 2.5.2: the speaker rule, with drafts on and off), and an emoji tweet on utf8mb3 tables — postmeta and posts converted (`ALTER TABLE … CONVERT TO CHARACTER SET utf8mb3`), WordPress storing the emoji as an entity, the notes job sent in the background with the emoji itself, and the notes arriving and stored; 2.6.0: the pill in the typos title ("Clean", "2 to fix"), the fixes read wrong → right with no pill in the body and no numbered list, the conflict line, the card (Copy in its top line, the caption at normal weight), and the layout as the browser draws it — the reminder a plain line with no box or icon, the draft with no inner box, its label for screen readers only, and the hint beside the button when the box is at least 420 px wide (just below it in the block editor's sidebar); 2.6.1: a save with More suggestions open and its summary focused redraws the box (the old element replaced) with the fold still open and focus on the new summary. 2.6.3: both jobs left queued — each cancelled and sent once directly with its usual timeout, both results shown without a reload (a 5 s direct notes reply keeps the box waiting), done in well under a minute, and the Costs page listing each part as "Sent again: never started" then "Done (sent directly)". Whether the two parts are sent together is timed in the browser: a `php -S` worker can accept both requests and serve them one after the other. `from-20.mjs` tests the upgrade from 2.0 on a site set up with `FROM_ZIP=<2.0 zip>`: stored 2.0 notes unchanged (one list, "In story order."), one fresh typo run, then (2.2.0) paragraphs to add with drafts and the ranked notes (2.5.0: folded, not drafted), and reuse again (2.6.0: the stored typo result compared by its pill and Checked line, since the body's look changed by design). It swaps the plugin symlink while the server runs, so serve that site with `php -d realpath_cache_size=0 -S …`.
