// The Custom App section of the conversation's customer inspector, when the mailbox has a callback
// URL (#customapp-mailboxes: their sections' titles). Tallport draws the inspector in the browser and
// asks for what modules add each time it shows a conversation's customer (tallport:inspector).
document.addEventListener('tallport:inspector', function (event) {
    var config = document.getElementById('customapp-mailboxes');
    var title = config ? JSON.parse(config.textContent)[String(event.detail.mailboxId)] : null;
    if (!title) {
        return;
    }
    var section = document.createElement('div');
    section.className = 'customapp-section';
    section.innerHTML = '<section class="conv-sidebar-block inspector-section"><h3></h3><p class="f-help">Loading…</p></section>';
    section.querySelector('h3').textContent = title;
    event.detail.element.appendChild(section);
    fetch('/customapp/content?conversation_id=' + encodeURIComponent(event.detail.conversationId), { credentials: 'same-origin' })
        .then(function (response) {
            // An error is JSON (no callback URL any more, no customer).
            return response.ok && (response.headers.get('Content-Type') || '').indexOf('text/html') === 0 ? response.text() : null;
        })
        .then(function (data) {
            if (data === null) {
                section.remove();
                return;
            }
            section.innerHTML = data;
            document.dispatchEvent(new CustomEvent('customapp:loaded'));
        })
        .catch(function (error) {
            console.error('Error loading customapp content:', error);
        });
});
