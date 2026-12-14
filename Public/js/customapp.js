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
            var type = response.headers.get('Content-Type') || '';
            if (response.ok && type.indexOf('text/html') === 0) {
                return response.text();
            }
            // Nothing to show is JSON (no callback URL any more, no customer): no section.
            if (response.ok && type.indexOf('application/json') === 0) {
                return null;
            }
            throw new Error('HTTP ' + response.status);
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
            // Said in the section, not hidden: a server error, a timeout, no connection.
            console.error('Error loading customapp content:', error);
            section.querySelector('.f-help').textContent = 'Couldn’t load: ' + error.message;
        });
});
