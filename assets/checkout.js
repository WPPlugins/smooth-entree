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

  const seatsBox = document.getElementById('smoothentree-seats');

  // picked: de stoelen die de gast op de plattegrond aanklikte, stoel => soort.
  const state = { types: {}, fee: 0, currency: 'EUR', busy: false, seating: null, picked: new Map() };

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

      state.seating = data.seating || null;
      renderSeats();
      syncSteppers();
      recalc();
    } catch (e) {
      // Zonder voorraadgegevens toch laten kopen: de server controleert het
      // alsnog, en dan krijgt de gast daar een net antwoord.
      recalc();
    }
  }

  /* Plattegrond ------------------------------------------------------------

     Alleen als het evenement genummerde plaatsen heeft. Een klik op een stoel
     zet hem in de keuze; het aantal bij die kaartsoort volgt dan de keuze en
     de plus en min gaan weg. Wie niets aanklikt, kiest gewoon een aantal en
     krijgt van de server de beste stoelen naast elkaar. */

  const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };

  const typeOrder = () => rows().map((row) => parseInt(row.dataset.type, 10));
  const zone = (typeId) => Math.max(0, typeOrder().indexOf(typeId)) % 6;

  const buyable = (typeId) => {
    const type = state.types[typeId];
    return !!type && type.on_sale && !type.sold_out;
  };

  const seatName = (section, row, n) =>
    section
      ? cfg.i18n.sectionSeat.replace('%1$s', section).replace('%2$s', row).replace('%3$s', n)
      : cfg.i18n.seat.replace('%1$s', row).replace('%2$s', n);

  const pickedOf = (typeId) => [...state.picked.values()].filter((id) => id === typeId).length;

  /** Het aantal bij een kaartsoort volgt de stoelen die gekozen zijn. */
  function syncSteppers() {
    if (!state.seating) return;

    rows().forEach((row) => {
      const typeId = parseInt(row.dataset.type, 10);
      const input = row.querySelector('[data-qty]');
      if (!input || input.disabled) return;

      const count = pickedOf(typeId);
      if (count > 0) {
        row.classList.add('is-seated-picked');
        input.readOnly = true;
        input.value = count;
      } else if (row.classList.contains('is-seated-picked')) {
        row.classList.remove('is-seated-picked');
        input.readOnly = false;
        input.value = 0;
      }
    });
  }

  function renderSeats(focusKey) {
    const seating = state.seating;

    if (!seatsBox || !seating || !seating.rows || !seating.rows.length) {
      if (seatsBox) seatsBox.hidden = true;
      return;
    }

    const taken = new Set(seating.taken || []);

    // Wat intussen door een ander is genomen, valt uit de keuze.
    for (const [key, typeId] of state.picked) {
      if (taken.has(key) || !buyable(typeId)) state.picked.delete(key);
    }

    seatsBox.hidden = false;
    seatsBox.textContent = '';
    seatsBox.append(el('h3', 'smoothentree-seats__title', cfg.i18n.seatsTitle));
    seatsBox.append(el('p', 'smoothentree-seats__help', cfg.i18n.seatsHelp));

    const map = el('div', 'smoothentree-seatmap');
    map.append(el('div', 'smoothentree-seatmap__stage', cfg.i18n.stage));

    let section = null;
    const zones = new Set();
    let wheelchairs = false;

    seating.rows.forEach((row) => {
      if (row.section !== section) {
        section = row.section;
        if (section) map.append(el('div', 'smoothentree-seatmap__section', section));
      }

      const line = el('div', 'smoothentree-seatmap__row');
      line.append(el('span', 'smoothentree-seatmap__label', row.label));

      row.seats.forEach((seat) => {
        if (!seat.key) {
          // Een stoel die niet verkocht wordt: een lege plek, zodat de rest
          // van de rij op zijn plaats blijft.
          line.append(el('span', 'smoothentree-seatmap__gap'));
        } else {
          const button = el('button', 'smoothentree-seat', String(seat.n));
          button.type = 'button';
          button.dataset.seat = seat.key;
          button.dataset.seatType = String(seat.type);
          button.style.setProperty('--zone', `var(--smoothentree-zone-${zone(seat.type)})`);

          const type = state.types[seat.type];
          const isTaken = taken.has(seat.key) || !buyable(seat.type);
          const isPicked = state.picked.has(seat.key);
          const parts = [seatName(row.section, row.label, seat.n)];

          if (seat.wheelchair) {
            button.classList.add('is-wheelchair');
            parts.push(cfg.i18n.wheelchair);
            wheelchairs = true;
          }
          if (isTaken) {
            button.classList.add('is-taken');
            button.disabled = true;
            parts.push(cfg.i18n.taken);
          } else if (type) {
            parts.push(`${type.name}, ${type.price}`);
            zones.add(seat.type);
          }
          if (isPicked) {
            button.classList.add('is-picked');
            parts.push(cfg.i18n.yourChoice);
          }

          button.setAttribute('aria-pressed', isPicked ? 'true' : 'false');
          button.setAttribute('aria-label', parts.join(', '));
          button.title = parts.join(', ');
          line.append(button);
        }

        if (seat.aisle) line.append(el('span', 'smoothentree-seatmap__aisle'));
      });

      line.append(el('span', 'smoothentree-seatmap__label', row.label));
      map.append(line);
    });

    const scroll = el('div', 'smoothentree-seatmap__scroll');
    scroll.append(map);
    seatsBox.append(scroll);

    const legend = el('ul', 'smoothentree-seatmap__legend');
    typeOrder()
      .filter((id) => zones.has(id))
      .forEach((id) => {
        const item = el('li', '', `${state.types[id].name} (${state.types[id].price})`);
        const dot = el('span', 'smoothentree-seat smoothentree-seat--dot');
        dot.style.setProperty('--zone', `var(--smoothentree-zone-${zone(id)})`);
        item.prepend(dot);
        legend.append(item);
      });
    const extra = [['is-picked', cfg.i18n.yourChoice], ['is-taken', cfg.i18n.taken]];
    if (wheelchairs) extra.splice(1, 0, ['is-wheelchair', cfg.i18n.wheelchair]);
    extra.forEach(([cls, label]) => {
      const item = el('li', '', label);
      item.prepend(el('span', `smoothentree-seat smoothentree-seat--dot ${cls}`));
      legend.append(item);
    });
    seatsBox.append(legend);

    if (state.picked.size) {
      const names = [];
      seating.rows.forEach((row) =>
        row.seats.forEach((seat) => {
          if (seat.key && state.picked.has(seat.key)) names.push(seatName(row.section, row.label, seat.n));
        }),
      );
      const picked = el('p', 'smoothentree-seats__picked', cfg.i18n.picked.replace('%s', names.join('; ')));
      const clear = el('button', 'smoothentree-seats__clear', cfg.i18n.clear);
      clear.type = 'button';
      clear.dataset.seatClear = '1';
      picked.append(clear);
      seatsBox.append(picked);
    }

    if (focusKey) {
      const again = seatsBox.querySelector(`[data-seat="${CSS.escape(focusKey)}"]`);
      if (again) again.focus();
    }
  }

  seatsBox?.addEventListener('click', (event) => {
    if (event.target.closest('[data-seat-clear]')) {
      state.picked.clear();
      syncSteppers();
      renderSeats();
      recalc();
      return;
    }

    const button = event.target.closest('[data-seat]');
    if (!button || button.disabled) return;

    const key = button.dataset.seat;
    const typeId = parseInt(button.dataset.seatType, 10);

    if (state.picked.has(key)) {
      state.picked.delete(key);
    } else {
      const max = state.types[typeId] ? state.types[typeId].max : 10;
      if (pickedOf(typeId) >= max) {
        show(cfg.i18n.maxSeats.replace('%d', max), 'warn');
        return;
      }
      state.picked.set(key, typeId);
    }

    show('');
    syncSteppers();
    renderSeats(key);
    recalc();
  });

  root.addEventListener('click', (event) => {
    const step = event.target.closest('[data-step]');
    if (!step) return;

    const input = step.closest('.smoothentree-buy__type').querySelector('[data-qty]');
    if (!input || input.disabled || input.readOnly) return;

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
          seats: [...state.picked.keys()],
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
