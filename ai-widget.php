<?php
// Chat widget markup. Included by index.php for signed-in users only.
$aiIsAdmin = ($_SESSION['role'] ?? '') === 'admin';
?>
<div id="ai-widget" data-csrf="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>" data-endpoint="ai.php" data-role="<?= $aiIsAdmin ? 'admin' : 'teacher' ?>">
    <button class="ai-fab" type="button" id="ai-toggle" aria-expanded="false" aria-controls="ai-panel" title="Ask AI (Ctrl+K)">
        <span aria-hidden="true">✦</span> Ask AI
    </button>
    <section class="ai-panel" id="ai-panel" hidden aria-label="AI assistant">
        <header class="ai-head">
            <div>
                <strong>Lumina Assistant</strong>
                <span class="ai-status"><i id="ai-status-dot" class="ai-dot" aria-hidden="true"></i><span id="ai-status-text">Records, attendance &amp; school help</span></span>
            </div>
            <div class="ai-head-actions">
                <button type="button" id="ai-expand" title="Expand / shrink" aria-label="Expand or shrink chat">⤢</button>
                <button type="button" id="ai-clear" title="Start a new chat" aria-label="Start a new chat">↺</button>
                <button type="button" id="ai-close" title="Close (Esc)" aria-label="Close">×</button>
            </div>
        </header>
        <div class="ai-log" id="ai-log" aria-live="polite"></div>
        <div class="ai-suggestions" id="ai-suggestions"></div>
        <form class="ai-form" id="ai-form" autocomplete="off">
            <button type="button" id="ai-mic" class="ai-mic" title="Speak instead of typing" aria-label="Speak instead of typing" aria-pressed="false">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15a3.5 3.5 0 0 0 3.5-3.5v-5a3.5 3.5 0 1 0-7 0v5A3.5 3.5 0 0 0 12 15Z"/><path d="M5.5 11.5a6.5 6.5 0 0 0 13 0M12 18v3"/></svg>
            </button>
            <button type="button" id="ai-mic-lang" class="ai-mic-lang" title="Voice language: English / Urdu" aria-label="Change voice language">EN</button>
            <textarea id="ai-input" rows="1" maxlength="4000" placeholder="e.g. Mark Grade 8 A present, Sara absent"></textarea>
            <button type="submit" id="ai-send" aria-label="Send">→</button>
        </form>
        <p class="ai-note"><span id="ai-count"></span>AI can make mistakes. Nothing is saved until you press Confirm.</p>
    </section>
</div>
