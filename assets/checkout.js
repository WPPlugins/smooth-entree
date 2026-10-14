/**
 * De koopknop op een evenementpagina.
 *
 * Geen framework, geen bundler: dit is een paar honderd regels en het draait
 * op de site van een cafe naast Divi en drie andere plugins. Hoe minder er
 * geladen wordt, hoe kleiner de kans dat iets botst.
 *
 * De voorraad komt hier binnen, niet uit de HTML. Dat is de les van de
 * gecachete afrekenpagina: alles wat per bezoeker verschilt of per minuut
 * verandert, haal je op met no-store.
 */
(() => {
  'use strict';

  const root = document.getElementById('smoothentree-buy');
  if (!root || typeof smoothentreeConfig === 'undefined') return;

  const cfg = smoothentreeConfig;
  const eventId = parseInt(root.dataset.event, 10);
  const form = document.getElementById('smoothentree-form');
  const notice = document.getElementById('smoothentree-notice');
  const totalEl = document.getElementById('smoothentree-total');
  const submit = document.getElementById('smoothentree-submit');

  const state = { types: {}, fee: 0, currency: 'EUR', busy: false };

  const money = (cents) =>
    new Intl.NumberFormat(document.documentElement.lang || 'nl-NL', {
      style: 'currency',
      currency: state.currency,
    }).format(cents / 100);

  const show = (text, kind = 'info') => {
    if (!notice) return;
    notice.textContent = text;
    notice.className = 'smoothentree-buy__notice is-' + kind;
    notice.hidden = !text;
  };

  const rows = () => [...root.querySelectorAll('.smoothentree-buy__type')];

  /**
   * Een regel op slot: het veld en allebei de knoppen.
   *
   * Alleen het invoerveld uitzetten is niet genoeg. De plus- en minknop zijn
   * gewone knoppen die het veld beschrijven, en die luisteren niet naar
   * disabled op iets anders. Een gast op een uitverkochte avond kon zo toch
   * naar een tikken, het formulier zien verschijnen en pas bij het afrekenen
   * te horen krijgen dat het op was.
   */
  const lock = (row) => {
    const input = row.querySelector('[data-qty]');
    if (input) {
      input.disabled = true;
      input.value = 0;
    }
    row.querySelectorAll('[data-step]').forEach((button) => {
      button.disabled = true;
    });
  };

  const selection = () =>
    rows()
      .map((row) => ({
        ticket_type_id: parseInt(row.dataset.type, 10),
        qty: parseInt(row.querySelector('[data-qty]').value, 10) || 0,
      }))
      .filter((item) => item.qty > 0);

  function recalc() {
    const items = selection();
    let total = 0;
    let count = 0;

    for (const item of items) {
      const type = state.types[item.ticket_type_id];
      if (!type) continue;
      total += (type.price_cents + (type.platform_fee_cents || 0)) * item.qty;
      count += item.qty;
    }

    total += state.fee * count;

    const free = total === 0 && count > 0;

    if (totalEl) totalEl.textContent = free ? cfg.i18n.free : money(total);
    if (form) form.hidden = count === 0;

    // Bij een gratis avond is "naar betalen" een verkeerde belofte: er komt
    // geen betaalpagina, de reservering is meteen rond.
    if (submit) submit.textContent = free ? cfg.i18n.reserve : cfg.i18n.pay;
  }

  /** Voorraad ophalen en de plus-knoppen begrenzen. */
  async function loadAvailability() {
    try {
      const res = await fetch(`${cfg.api}/events/${eventId}/availability`, {
        headers: { Accept: 'application/json' },
        cache: 'no-store',
      });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const data = await res.json();

      state.fee = data.service_fee_cents || 0;

      for (const type of data.ticket_types) {
        state.types[type.id] = type;

        const row = root.querySelector(`.smoothentree-buy__type[data-type="${type.id}"]`);
        if (!row) continue;

        const input = row.querySelector('[data-qty]');
        const label = row.querySelector('[data-avail]');

        // De vergoeding van Smooth Entree per kaartje, live: kwam de pagina
        // uit de cache van voor een tariefwijziging, dan klopt het zo toch.
        const platform = row.querySelector('[data-platform]');
        if (platform) {
          const fee = type.platform_fee_cents || 0;
          platform.textContent = fee > 0 ? cfg.i18n.platformFee.replace('%s', money(fee)) : '';
          platform.hidden = fee <= 0;
        }

        if (!type.on_sale) {
          row.classList.add('is-closed');
          lock(row);
          if (label) label.textContent = cfg.i18n.salesClosed;
          continue;
        }

        if (type.sold_out) {
          row.classList.add('is-soldout');
          lock(row);
          if (label) label.textContent = cfg.i18n.soldOut;
          continue;
        }

        input.max = type.max;

        // Stond er al meer in het veld dan er nog is (bijvoorbeeld omdat de
        // pagina uit de cache kwam), dan meteen bijstellen in plaats van de
        // gast op "net uitverkocht" te laten lopen.
        if ((parseInt(input.value, 10) || 0) > type.max) {
          input.value = type.max;
        }

        // Alleen waarschuwen als het echt bijna op is. "Nog 47" leest als
        // ruimte zat en zet niemand aan tot iets.
        if (label && !type.unlimited && type.available <= 10) {
          label.textContent = cfg.i18n.left.replace('%d', type.available);
        }
      }

      if (data.event.cancelled) {
        show(cfg.i18n.salesClosed, 'warn');
        rows().forEach(lock);
      }

      recalc();
    } catch (e) {
      // Zonder voorraadgegevens toch laten kopen: de server controleert het
      // alsnog, en dan krijgt de gast daar een net antwoord.
      recalc();
    }
  }

  root.addEventListener('click', (event) => {
    const step = event.target.closest('[data-step]');
    if (!step) return;

    const input = step.closest('.smoothentree-buy__type').querySelector('[data-qty]');
    if (!input || input.disabled) return;

    const delta = parseInt(step.dataset.step, 10);

    // Nul is een geldig maximum: dan is er niets meer. Vandaar Number.isNaN
    // en niet de gebruikelijke "of anders tien", want die maakte van nul
    // stilletjes tien.
    const limit = parseInt(input.max, 10);
    const max = Number.isNaN(limit) ? 10 : limit;

    input.value = Math.max(0, Math.min(max, (parseInt(input.value, 10) || 0) + delta));
    recalc();
  });

  root.addEventListener('input', (event) => {
    if (event.target.matches('[data-qty]')) recalc();
  });

  submit?.addEventListener('click', async () => {
    if (state.busy) return;

    const items = selection();
    if (!items.length) return show(cfg.i18n.pickOne, 'warn');

    // Voorzichtig met deze velden: het formulier is vanuit het thema te
    // overschrijven, en dan kan er een ontbreken. Dat mag hooguit een
    // foutmelding opleveren, geen kapotte knop.
    const value = (id) => document.getElementById(id)?.value.trim() ?? '';

    const name = value('smoothentree-name');
    const email = value('smoothentree-email');

    if (!name || !email) return show(cfg.i18n.fillIn, 'warn');

    state.busy = true;
    submit.disabled = true;
    const label = submit.textContent;
    submit.textContent = cfg.i18n.busy;
    show('');

    try {
      const res = await fetch(`${cfg.api}/checkout`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        cache: 'no-store',
        body: JSON.stringify({
          event_id: eventId,
          items,
          buyer: { name, email },
          website: value('smoothentree-website'),
          locale: document.documentElement.lang || '',
        }),
      });

      const data = await res.json();

      if (!res.ok) {
        show(data.message || cfg.i18n.error, 'error');

        // Net uitverkocht: de voorraad opnieuw ophalen zodat het scherm klopt
        // met de werkelijkheid voordat iemand het nog eens probeert.
        if (res.status === 409) await loadAvailability();
        return;
      }

      // Betalen lukt even niet, maar de plek staat vast: de bedankt-pagina
      // legt uit hoe het verder gaat.
      window.location.assign(data.deferred && data.thankyou_url ? data.thankyou_url : data.checkout_url);
    } catch (e) {
      show(cfg.i18n.error, 'error');
    } finally {
      state.busy = false;
      submit.disabled = false;
      submit.textContent = label;
    }
  });

  loadAvailability();
})();
