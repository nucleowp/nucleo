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

// Form con data-navigate: l'invio va alla pagina corrente con il parametro del campo aggiornato, senza evento verso le collection.
for (const form of document.querySelectorAll('form[data-navigate]')) {
  form.addEventListener('submit', (event) => {
    const input = form.querySelector('.nc-search__field');
    if (!input || !input.name) {
      return;
    }

    event.preventDefault();
    const url = new URL(location.href);
    if (input.value === '') {
      url.searchParams.delete(input.name);
    } else {
      url.searchParams.set(input.name, input.value);
    }
    location.assign(url.href);
  });
}
