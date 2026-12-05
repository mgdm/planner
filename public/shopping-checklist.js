let updatingChecklist = false;

document.addEventListener('submit', async (event) => {
    const form = event.target;
    const button = event.submitter;
    if (!form.matches('.checklist-state') || !button) {
        return;
    }
    event.preventDefault();
    if (updatingChecklist) {
        return;
    }

    const checklist = document.getElementById('shopping-checklist');
    const item = form.closest('.checklist-item');
    const name = item.querySelector('.checklist-item-name').textContent;
    const fields = new URLSearchParams(new FormData(form));
    fields.set(button.name, button.value);
    const resume = button.value === 'needed' ? item.id : fields.get('resume');
    const previousTarget = document.getElementById(resume);
    const previousTop = previousTarget?.getBoundingClientRect().top;

    updatingChecklist = true;
    form.setAttribute('aria-busy', 'true');
    form.querySelector('.checklist-feedback').textContent = '';

    try {
        const response = await fetch(form.action, { method: 'POST', body: fields });
        if (!response.ok || !response.redirected) {
            throw new Error('The item update did not return the checklist.');
        }
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const replacement = page.getElementById('shopping-checklist');
        if (!replacement) {
            throw new Error('The updated checklist is missing.');
        }

        // Keep any open item details and unsaved input while the list is refreshed.
        for (const previous of checklist.querySelectorAll('.checklist-item')) {
            const updated = page.getElementById(previous.id);
            if (previous.id === item.id || previous.dataset.state !== updated?.dataset.state || !previous.querySelector('details[open]')) {
                continue;
            }
            previous.querySelector('[name="resume"]').value = updated.querySelector('[name="resume"]').value;
            updated.replaceWith(previous);
        }

        const finished = replacement.querySelector('.checklist-finished');
        if (finished && checklist.querySelector('.checklist-finished')?.open) {
            finished.open = true;
        }
        checklist.replaceWith(replacement);
        const target = document.getElementById(resume === 'shopping-checklist' ? 'shopping-checklist-heading' : resume)
            || document.getElementById('shopping-checklist-heading');
        const focusTarget = target.querySelector('.checklist-state button') || target;
        focusTarget.focus({ preventScroll: true });
        if (previousTop >= 0 && previousTop < window.innerHeight) {
            window.scrollBy(0, target.getBoundingClientRect().top - previousTop);
        }
        if (focusTarget.getBoundingClientRect().bottom > window.innerHeight || focusTarget.getBoundingClientRect().top < 0) {
            focusTarget.scrollIntoView({ block: 'nearest' });
        }

        const messages = { bought: 'marked bought', already_have: 'marked already have', needed: 'moved to needed' };
        document.getElementById('shopping-checklist-status').textContent = name + ' ' + messages[button.value] + '.';
    } catch {
        form.querySelector('.checklist-feedback').textContent = 'Could not confirm the update. Try again.';
    } finally {
        updatingChecklist = false;
        form.removeAttribute('aria-busy');
    }
});
