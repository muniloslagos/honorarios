document.querySelectorAll('input[type="file"][data-pdf-picker]').forEach(input => {
    const picker = document.createElement('div');
    picker.className = 'pdf-picker';
    const choice = document.createElement('span');
    choice.className = 'pdf-picker-choice';
    const icon = document.createElement('span');
    icon.textContent = '↑';
    icon.setAttribute('aria-hidden', 'true');
    const action = document.createElement('span');
    action.setAttribute('aria-hidden', 'true');
    const name = document.createElement('span');
    name.className = 'pdf-picker-name';
    name.setAttribute('role', 'status');
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'pdf-picker-remove';
    remove.textContent = 'Quitar';
    remove.setAttribute('aria-label', 'Quitar el PDF seleccionado');
    input.before(picker);
    input.classList.add('pdf-picker-input');
    choice.append(icon, action, input);
    picker.append(choice, name, remove);
    const update = () => {
        const file = input.files[0];
        action.textContent = input.dataset.savedPdfName ? 'Cargar nuevamente' : (file ? 'Cambiar PDF' : 'Seleccionar PDF');
        name.textContent = file ? file.name : (input.dataset.savedPdfName || 'Ningún PDF seleccionado');
        remove.hidden = !file;
    };
    input.addEventListener('change', update);
    input.form?.addEventListener('reset', () => setTimeout(update, 0));
    remove.addEventListener('click', () => {
        input.value = '';
        input.dispatchEvent(new Event('change', {bubbles:true}));
        input.focus();
    });
    update();
});
