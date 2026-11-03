/**
 * De bedankt-pagina.
 *
 * Pollt op de orderstatus tot de betaling rond is. Reden: bij iDEAL is de gast
 * soms eerder terug dan de bevestiging van de bank. Serverside renderen zou
 * betekenen dat de gast zelf moet verversen, en dat doet niemand.
 *
 * Na anderhalve minuut stoppen we met pollen en zeggen we eerlijk dat het
 * langer duurt; de mail volgt dan vanzelf.
 */
(() => {
  'use strict';

  const box = document.getElementById('smoothentree-order');
  if (!box || typeof smoothentreeOrder === 'undefined') return;

  const cfg = smoothentreeOrder;
  const url = `${cfg.api}/orders/${cfg.uuid}/status?t=${encodeURIComponent(cfg.token)}`;
  const started = Date.now();
  let timer = null;

  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  /**
   * Welke avond dit is.
   *
   * Zonder deze regels is de bedankt-pagina twee QR-codes zonder avond erbij.
   * Wie er een schermafbeelding van maakt en die een week later terugkijkt,
   * weet niet meer waar hij naartoe moet.
   */
  function eventHeader(data) {
    if (!data.event_title) return '';

    const title = data.event_url
      ? `<a href="${esc(data.event_url)}">${esc(data.event_title)}</a>`
      : esc(data.event_title);

    const lines = [data.event_when, data.venue]
      .filter(Boolean)
      .map((line) => `<div>${esc(line)}</div>`)
      .join('');

    // Een kaartje is snel gekocht en net zo snel vergeten; in de agenda blijft
    // het staan.
    const agenda = data.ics_url
      ? `<div><a class="smoothentree-buy__ics" rel="nofollow" href="${esc(data.ics_url)}">${esc(cfg.i18n.calendar)}</a></div>`
      : '';

    return `<div class="smoothentree-order__event"><h3>${title}</h3>${lines}${agenda}</div>`;
  }

  function renderTickets(data) {
    const mail = data.mail_status === 'failed' || data.mail_status === 'bounced'
      ? `<p class="smoothentree-mail-warn">${esc(cfg.i18n.mailFailed)}</p>`
      : `<p>${esc(cfg.i18n.mailed.replace('%s', data.buyer_email))}</p>`;

    const tickets = data.tickets.map((t) => `
      <div class="smoothentree-ticket${t.used ? ' is-used' : ''}">
        ${t.qr ? `<img src="${esc(t.qr)}" alt="" width="180" height="180">` : ''}
        <div>
          ${t.seat ? `<div class="smoothentree-ticket__seat">${esc(t.seat)}</div>` : ''}
          ${t.attendee ? `<div><strong>${esc(t.attendee)}</strong></div>` : ''}
          <div class="smoothentree-ticket__code">${esc(t.display_code)}</div>
          ${t.used ? `<div>${esc(cfg.i18n.used)}</div>` : ''}
        </div>
      </div>`).join('');

    const number = data.number
      ? `<p class="smoothentree-order__number">${esc(cfg.i18n.order.replace('%s', data.number))} &middot; ${esc(data.total)}</p>`
      : '';

    box.innerHTML = `
      <h2>${esc(cfg.i18n.paid)}</h2>
      ${eventHeader(data)}
      ${mail}
      <p>${esc(cfg.i18n.save)}</p>
      <div class="smoothentree-tickets">${tickets}</div>
      ${number}`;
  }

  function renderPending(slow) {
    box.innerHTML = `<p>${esc(slow ? cfg.i18n.slow : cfg.i18n.waiting)}</p>`;
  }

  /** Een link terug naar de avond, zodat een doodlopende melding dat niet is. */
  function backLink(data) {
    if (!data || !data.event_url) return '';

    return `<p><a href="${esc(data.event_url)}">${esc(cfg.i18n.backToEvent)}</a></p>`;
  }

  /**
   * Betalen lukte niet door een storing, en de plek staat vast. Zeggen tot
   * wanneer, en een knop om het nu te proberen; lukt dat nog niet, dan zegt
   * de server dat ook.
   */
  function renderDeferred(data) {
    let text = cfg.i18n.deferred.replace('%s', data.held_until || '');
    if (data.pay_at_door) text = cfg.i18n.deferredDoor;
    else if (data.paylink_sent) text = cfg.i18n.deferredAgain;

    box.innerHTML = `
      ${eventHeader(data)}
      <p>${esc(text)}</p>
      <button type="button" id="smoothentree-retry" class="smoothentree-buy__submit">${esc(cfg.i18n.payNow)}</button>
      <p id="smoothentree-retry-note" hidden></p>`;

    document.getElementById('smoothentree-retry').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const note = document.getElementById('smoothentree-retry-note');
      button.disabled = true;

      try {
        const res = await fetch(`${cfg.api}/orders/${cfg.uuid}/retry?t=${encodeURIComponent(cfg.token)}`, {
          method: 'POST',
          cache: 'no-store',
        });
        const result = await res.json();

        if (result.checkout_url) {
          window.location.assign(result.checkout_url);
          return;
        }

        note.textContent = result.message || cfg.i18n.retryFailed;
        note.hidden = false;
      } catch (e) {
        note.textContent = cfg.i18n.retryFailed;
        note.hidden = false;
      }

      button.disabled = false;
    });
  }

  function renderFailed(data) {
    box.innerHTML = `
      ${eventHeader(data)}
      <p>${esc(cfg.i18n.failed)}</p>
      <button type="button" id="smoothentree-retry" class="smoothentree-buy__submit">${esc(cfg.i18n.retry)}</button>
      ${backLink(data)}`;

    document.getElementById('smoothentree-retry').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      button.disabled = true;

      try {
        const res = await fetch(`${cfg.api}/orders/${cfg.uuid}/retry?t=${encodeURIComponent(cfg.token)}`, {
          method: 'POST',
          cache: 'no-store',
        });
        const result = await res.json();

        if (result.checkout_url) {
          window.location.assign(result.checkout_url);
          return;
        }

        // Een reservering die inmiddels verlopen of geannuleerd is valt niet
        // meer te betalen. Dat hoort te blijken uit de knop, niet uit een
        // knop die niets doet.
        box.innerHTML = `<p>${esc(result.message || cfg.i18n.retryFailed)}</p>${backLink(data)}`;
      } catch (e) {
        button.disabled = false;
      }
    });
  }

  async function poll() {
    try {
      const res = await fetch(url, { cache: 'no-store', headers: { Accept: 'application/json' } });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const data = await res.json();

      if (data.status === 'paid' || data.status === 'partially_refunded') {
        clearInterval(timer);
        renderTickets(data);
        return;
      }

      if (data.status === 'expired' || data.status === 'cancelled') {
        clearInterval(timer);
        box.innerHTML = `${eventHeader(data)}<p>${esc(cfg.i18n.expired)}</p>${backLink(data)}`;
        return;
      }

      // Betalen lukte niet door een storing: de plek staat vast. Eerst dit,
      // want er loopt dan ook geen betaling.
      if (data.deferred) {
        clearInterval(timer);
        renderDeferred(data);
        return;
      }

      // Een betaling die is mislukt of afgebroken: aanbieden om het opnieuw
      // te proberen zolang de reservering nog loopt.
      if (data.payment_open === false) {
        clearInterval(timer);
        renderFailed(data);
        return;
      }

      const elapsed = Date.now() - started;
      renderPending(elapsed > 25000);

      if (elapsed > 90000) {
        clearInterval(timer);
        renderPending(true);
      }
    } catch (e) {
      // Netwerkfout: gewoon doorgaan met pollen. Een tijdelijke hapering is
      // geen reden om de gast een foutmelding te tonen.
    }
  }

  poll();
  timer = setInterval(poll, 2000);
})();
