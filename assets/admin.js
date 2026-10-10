/*
  Het kleine beetje gedrag van de beheerschermen. Stond eerder als onclick in
  de knoppen zelf; hier hoort het, en de knoppen zeggen alleen nog met een
  data-attribuut wat ze willen.

    data-smoothentree-confirm="vraag"   eerst vragen, dan pas doorgaan
    data-smoothentree-select            het hele veld selecteren bij een klik
    data-smoothentree-print             de pagina afdrukken
    data-smoothentree-media="veld-id"   een afbeelding uit de mediabibliotheek
                                        kiezen; het id gaat in dat veld
    data-smoothentree-media-clear="id"  die keuze weer leegmaken
*/
(() => {
  'use strict';

  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;

    if (!target) {
      return;
    }

    const confirmEl = target.closest('[data-smoothentree-confirm]');
    if (confirmEl && !window.confirm(confirmEl.getAttribute('data-smoothentree-confirm'))) {
      event.preventDefault();
      return;
    }

    const selectEl = target.closest('[data-smoothentree-select]');
    if (selectEl && typeof selectEl.select === 'function') {
      selectEl.select();
      return;
    }

    if (target.closest('[data-smoothentree-print]')) {
      event.preventDefault();
      window.print();
      return;
    }

    const mediaEl = target.closest('[data-smoothentree-media]');
    if (mediaEl && window.wp && window.wp.media) {
      event.preventDefault();
      pickImage(mediaEl);
      return;
    }

    const clearEl = target.closest('[data-smoothentree-media-clear]');
    if (clearEl) {
      event.preventDefault();
      setImage(clearEl.getAttribute('data-smoothentree-media-clear'), '', '');
    }
  });

  // De preview naast het veld heeft het id van het veld met "-preview" erachter.
  function setImage(fieldId, id, url) {
    const field = document.getElementById(fieldId);
    const preview = document.getElementById(fieldId + '-preview');

    if (field) {
      field.value = id;
    }

    if (preview) {
      preview.hidden = '' === url;
      preview.src = url;
    }
  }

  let frame = null;

  function pickImage(button) {
    const fieldId = button.getAttribute('data-smoothentree-media');

    if (!frame) {
      frame = window.wp.media({
        title: button.getAttribute('data-title') || '',
        button: { text: button.getAttribute('data-button') || '' },
        library: { type: 'image' },
        multiple: false,
      });
    }

    frame.off('select');
    frame.on('select', () => {
      const chosen = frame.state().get('selection').first().toJSON();
      const sizes = chosen.sizes || {};
      const url = (sizes.medium || sizes.full || chosen).url || '';
      setImage(fieldId, String(chosen.id), url);
    });

    frame.open();
  }
})();
