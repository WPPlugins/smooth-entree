/*
  Het kleine beetje gedrag van de beheerschermen. Stond eerder als onclick in
  de knoppen zelf; hier hoort het, en de knoppen zeggen alleen nog met een
  data-attribuut wat ze willen.

    data-smoothentree-confirm="vraag"   eerst vragen, dan pas doorgaan
    data-smoothentree-select            het hele veld selecteren bij een klik
    data-smoothentree-print             de pagina afdrukken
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
    }
  });
})();
