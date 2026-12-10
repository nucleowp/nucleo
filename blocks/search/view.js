// Pulsante di svuotamento: visibile solo se il campo ha testo; al click svuota il campo e lo rimette a fuoco.
for (const clear of document.querySelectorAll('.nc-search__clear')) {
  const input = clear.parentElement?.querySelector('.nc-search__field');
  if (!input) {
    continue;
  }

  const sync = () => {
    clear.hidden = input.value === '';
  };

  input.addEventListener('input', sync);
  clear.addEventListener('click', () => {
    input.value = '';
    input.focus();
    input.dispatchEvent(new Event('input', { bubbles: true }));
  });

  sync();
}
