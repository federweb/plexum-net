<?php
/**
 * Secure Notes — page shell. Served through PHP (not static HTML) so the
 * security headers below are real HTTP headers on every web server.
 */
$cfg = require __DIR__ . '/config.php';

header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$clientCfg = [
    'maxTitle'       => $cfg['max_title_length'],
    'maxBody'        => $cfg['max_body_length'],
    'maxPrivateText' => $cfg['max_private_text_length'],
    'iterations'     => $cfg['pbkdf2_iterations'],
];

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function views_label($v) { return $v === 0 ? 'Unlimited' : ($v === 1 ? '1 time' : $v . ' times'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Secure Notes &middot; NodePulse</title>
    <link rel="stylesheet" href="style.css">
</head>
<body data-config="<?= h(json_encode($clientCfg)) ?>">
    <a href="/" class="dash-back">&larr; Dashboard</a>

    <header class="sn-header">
        <div class="sn-logo"><span class="logo-dot"></span><span class="logo-text">SECURE NOTES</span></div>
        <p class="sn-tagline">Public board &middot; Private vault &middot; Encrypted</p>
    </header>

    <nav class="sn-tabs" role="tablist" aria-label="Sections">
        <button type="button" class="sn-tab is-active" data-view="board" role="tab">Public board</button>
        <button type="button" class="sn-tab" data-view="new" role="tab">+ New note</button>
        <button type="button" class="sn-tab" data-view="private" role="tab">Open private note</button>
    </nav>

    <main class="sn-main">

        <!-- ================= BOARD ================= -->
        <section class="sn-card sn-view" id="view-board">
            <div class="sn-board-head">
                <h2 class="sn-title"><span class="sn-bar"></span>Public notes <span class="sn-count" id="noteCount">0</span></h2>
                <div class="sn-tools">
                    <div class="sn-seg" role="group" aria-label="Sort notes">
                        <button type="button" class="sn-seg-btn is-active" data-sort="newest">Newest</button>
                        <button type="button" class="sn-seg-btn" data-sort="soonest">Expiring soon</button>
                    </div>
                    <button type="button" id="refreshBtn" class="sn-icon-btn" title="Refresh" aria-label="Refresh">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10"/><path d="M20.49 15a9 9 0 0 1-14.85 3.36L1 14"/></svg>
                    </button>
                </div>
            </div>
            <p class="sn-hint">Click a note to read it. Notes with a view limit disappear after their last view.</p>
            <ul id="noteList" class="sn-list" aria-live="polite"></ul>
            <div id="emptyState" class="sn-empty hidden">
                <div class="sn-empty-ring"></div>
                <p>The board is empty.</p>
                <button type="button" class="btn-ghost" data-goto="new">Write the first note</button>
            </div>
            <p id="boardMsg" class="sn-msg" role="status"></p>
        </section>

        <!-- ================= NEW NOTE ================= -->
        <section class="sn-card sn-view hidden" id="view-new">
            <form id="newForm" autocomplete="off" novalidate>
                <h2 class="sn-title"><span class="sn-bar"></span>Who can read this note?</h2>
                <div class="sn-kind">
                    <label class="sn-kind-opt">
                        <input type="radio" name="kind" value="public" checked>
                        <span class="sn-kind-box">
                            <span class="sn-kind-name">Public</span>
                            <span class="sn-kind-desc">Anyone can read it. It disappears after a set time or number of views.</span>
                        </span>
                    </label>
                    <label class="sn-kind-opt">
                        <input type="radio" name="kind" value="private">
                        <span class="sn-kind-box">
                            <span class="sn-kind-name">Private</span>
                            <span class="sn-kind-desc">Only you, with a password. Encrypted in your browser, never expires.</span>
                        </span>
                    </label>
                </div>

                <div class="sn-field">
                    <label for="fTitle">Title</label>
                    <input id="fTitle" type="text" maxlength="<?= (int)$cfg['max_title_length'] ?>" placeholder="Give your note a name">
                    <div class="sn-counter"><span id="titleCount">0</span>/<?= (int)$cfg['max_title_length'] ?></div>
                </div>
                <div class="sn-field">
                    <label for="fBody">Text</label>
                    <textarea id="fBody" rows="6" placeholder="Write text or paste links. Links become clickable."></textarea>
                    <div class="sn-counter"><span id="bodyCount">0</span>/<span id="bodyMax"><?= (int)$cfg['max_body_length'] ?></span></div>
                </div>

                <!-- Public options -->
                <div id="publicOpts">
                    <div class="sn-field">
                        <label>Disappears after</label>
                        <div class="sn-chips" data-group="ttl">
                            <?php foreach ($cfg['expirations'] as $sec => $label): ?>
                            <label class="sn-chip"><input type="radio" name="ttl" value="<?= (int)$sec ?>"<?= $sec === $cfg['default_expiration'] ? ' checked' : '' ?>><span><?= h($label) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="sn-field">
                        <label>Can be read</label>
                        <div class="sn-chips" data-group="views">
                            <?php foreach ($cfg['view_limits'] as $v): ?>
                            <label class="sn-chip"><input type="radio" name="views" value="<?= (int)$v ?>"<?= $v === $cfg['default_view_limit'] ? ' checked' : '' ?>><span><?= h(views_label($v)) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <label class="sn-check">
                        <input type="checkbox" id="fLinkOnly">
                        <span><strong>Link only</strong> &mdash; don't show it on the board. Only people with the link can open it (end-to-end encrypted, the key is inside the link).</span>
                    </label>
                </div>

                <!-- Private options -->
                <div id="privateOpts" class="hidden">
                    <div class="sn-field">
                        <label for="fPass">Password</label>
                        <input id="fPass" type="password" autocomplete="new-password" placeholder="At least 10 characters">
                        <div class="sn-strength"><div id="strengthBar"></div></div>
                        <div class="sn-strength-label" id="strengthLabel"></div>
                    </div>
                    <div class="sn-field">
                        <label for="fPass2">Repeat password</label>
                        <input id="fPass2" type="password" autocomplete="new-password">
                    </div>
                    <p class="sn-warn">There is no recovery. If you lose the note ID or the password, nobody can read the note again &mdash; not even the server owner.</p>
                </div>

                <div class="sn-actions">
                    <button type="submit" id="submitBtn" class="btn-primary"><span class="btn-label">Publish note</span><span class="btn-spinner"></span></button>
                    <p id="formMsg" class="sn-msg" role="status"></p>
                </div>
            </form>

            <!-- Result after creation -->
            <div id="newResult" class="sn-result hidden">
                <h2 class="sn-title"><span class="sn-bar"></span><span id="resTitle">Done</span></h2>
                <p id="resText" class="sn-result-text"></p>
                <div class="sn-copyrow" id="resRow1">
                    <label id="resLabel1"></label>
                    <div class="sn-copy"><input type="text" id="resValue1" readonly><button type="button" class="btn-ghost" data-copy="resValue1">Copy</button></div>
                </div>
                <div class="sn-copyrow hidden" id="resRow2">
                    <label id="resLabel2"></label>
                    <div class="sn-copy"><input type="text" id="resValue2" readonly><button type="button" class="btn-ghost" data-copy="resValue2">Copy</button></div>
                </div>
                <div class="sn-actions">
                    <button type="button" class="btn-primary" id="anotherBtn">Write another note</button>
                    <button type="button" class="btn-ghost" data-goto="board">Go to the board</button>
                </div>
            </div>
        </section>

        <!-- ================= OPEN PRIVATE ================= -->
        <section class="sn-card sn-view hidden" id="view-private">
            <form id="privForm" autocomplete="off" novalidate>
                <h2 class="sn-title"><span class="sn-bar"></span>Open a private note</h2>
                <p class="sn-hint">Enter the note ID and its password. The note is decrypted in your browser.</p>
                <div class="sn-field">
                    <label for="pId">Note ID</label>
                    <input id="pId" type="text" maxlength="32" spellcheck="false" placeholder="32 characters, e.g. 3f9a…">
                </div>
                <div class="sn-field">
                    <label for="pPass">Password</label>
                    <input id="pPass" type="password" autocomplete="current-password">
                </div>
                <div class="sn-actions">
                    <button type="submit" id="openBtn" class="btn-primary"><span class="btn-label">Decrypt</span><span class="btn-spinner"></span></button>
                    <p id="privMsg" class="sn-msg" role="status"></p>
                </div>
            </form>

            <div id="privResult" class="sn-result hidden">
                <h3 class="sn-note-title" id="privTitle"></h3>
                <div class="sn-note-text" id="privText"></div>
                <div class="sn-note-foot"><span id="privCreated"></span></div>
                <div class="sn-actions">
                    <button type="button" class="btn-ghost" id="privCopy">Copy text</button>
                    <button type="button" class="btn-ghost" id="privClose">Close</button>
                    <button type="button" class="btn-danger" id="privDelete">Delete note</button>
                </div>
            </div>
        </section>

        <!-- ================= LINK-ONLY NOTE ================= -->
        <section class="sn-card sn-view hidden" id="view-link">
            <h2 class="sn-title"><span class="sn-bar"></span>Someone shared a note with you</h2>
            <div id="linkIntro">
                <p class="sn-result-text" id="linkInfo">Checking the note&hellip;</p>
                <div class="sn-actions">
                    <button type="button" id="revealBtn" class="btn-primary hidden"><span class="btn-label">Reveal note</span><span class="btn-spinner"></span></button>
                </div>
            </div>
            <div id="linkResult" class="sn-result hidden">
                <h3 class="sn-note-title" id="linkTitle"></h3>
                <div class="sn-note-text" id="linkText"></div>
                <div class="sn-note-foot"><span id="linkFoot"></span></div>
                <div class="sn-actions">
                    <button type="button" class="btn-ghost" id="linkCopy">Copy text</button>
                </div>
            </div>
            <p id="linkMsg" class="sn-msg" role="status"></p>
            <div class="sn-actions"><button type="button" class="btn-ghost" data-goto="board">Go to the public board</button></div>
        </section>
    </main>

    <footer class="sn-footer">No tracking &middot; Public notes self-destruct &middot; Private notes are zero-knowledge</footer>

    <div id="toast" class="sn-toast" role="status" aria-live="polite"></div>

    <script src="app.js"></script>
    <script src="/nodepulse-sw.js"></script>
</body>
</html>
