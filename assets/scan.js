/*
  De deurscanner. Hoort bij templates/scan/app.php.

  De gegevens van de server (adressen en teksten) komen binnen via
  wp_localize_script als SMOOTHENTREE_SCAN; zie src/Scan/AppRoute.php.
*/
(() => {
  'use strict';

  // Adressen en teksten komen van de server; zie AppRoute::renderApp().
  const { api: API, sw: SW, jsqr: JSQR, t: T, version: VERSION } = window.SMOOTHENTREE_SCAN;

  // ---- opslag -------------------------------------------------------------
  // localStorage voor instellingen, IndexedDB voor het manifest en de outbox.
  // Een avond met 150 kaartjes is een paar kilobyte; dat past ruim.
  const store = {
    get: (k, d) => { try { return JSON.parse(localStorage.getItem('smoothentree.' + k)) ?? d; } catch { return d; } },
    set: (k, v) => { try { localStorage.setItem('smoothentree.' + k, JSON.stringify(v)); } catch {} },
  };

  let db = null;
  const openDb = () => new Promise((resolve) => {
    const req = indexedDB.open('smoothentree-scan', 1);
    req.onupgradeneeded = () => {
      const d = req.result;
      if (!d.objectStoreNames.contains('tickets')) d.createObjectStore('tickets', { keyPath: 'code' });
      if (!d.objectStoreNames.contains('outbox')) d.createObjectStore('outbox', { keyPath: 'client_scan_id' });
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => resolve(null);
  });

  const tx = (name, mode, fn) => new Promise((resolve) => {
    if (!db) return resolve(null);
    const t = db.transaction(name, mode);
    const result = fn(t.objectStore(name));
    t.oncomplete = () => resolve(result && result.result !== undefined ? result.result : result);
    t.onerror = () => resolve(null);
  });

  const putAll = (name, rows) => tx(name, 'readwrite', (s) => { rows.forEach((r) => s.put(r)); });
  const getAll = (name) => new Promise((resolve) => {
    if (!db) return resolve([]);
    const req = db.transaction(name, 'readonly').objectStore(name).getAll();
    req.onsuccess = () => resolve(req.result || []);
    req.onerror = () => resolve([]);
  });
  const getOne = (name, key) => new Promise((resolve) => {
    if (!db) return resolve(null);
    const req = db.transaction(name, 'readonly').objectStore(name).get(key);
    req.onsuccess = () => resolve(req.result || null);
    req.onerror = () => resolve(null);
  });
  const del = (name, key) => tx(name, 'readwrite', (s) => s.delete(key));

  // ---- handtekening -------------------------------------------------------
  // Dezelfde HMAC als op de server, zodat het apparaat offline kan zien of een
  // QR uit deze zaal komt. Zonder dit zou "offline scannen" betekenen: alles
  // toelaten wat op een kaartje lijkt.
  const B32 = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

  async function sign(code, secret) {
    const enc = new TextEncoder();
    const key = await crypto.subtle.importKey('raw', enc.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    const mac = new Uint8Array(await crypto.subtle.sign('HMAC', key, enc.encode(code)));
    let bits = '';
    mac.forEach((b) => { bits += b.toString(2).padStart(8, '0'); });
    let out = '';
    for (let i = 0; i + 5 <= bits.length && out.length < 8; i += 5) out += B32[parseInt(bits.slice(i, i + 5), 2)];
    return out;
  }

  const normalize = (s) => (s || '').toUpperCase().replace(/[-. ]/g, '')
    .replace(/O/g, '0').replace(/[IL]/g, '1').replace(/U/g, 'V').replace(/[^0-9A-Z]/g, '');

  // ---- toestand -----------------------------------------------------------
  const state = {
    token: store.get('token', ''),
    eventId: store.get('eventId', 0),
    secret: store.get('secret', ''),
    lastSync: store.get('lastSync', ''),
    // Waar het bladeren door het manifest gebleven was, bij gelijke tijd.
    lastAfterId: store.get('lastAfterId', 0),
    counts: { total: 0, checked_in: 0 },
    scannedHere: new Set(store.get('scannedHere', [])),
    // De kaartsoorten van vanavond, voor het verkopen aan de deur. Komen mee
    // met het manifest en worden bewaard, zodat het paneel ook meteen na het
    // openklappen iets laat zien.
    types: store.get('types', []),
    // Wanneer de site voor het laatst antwoordde, en of de laatste poging
    // lukte. navigator.onLine alleen is niet genoeg: op wifi zonder internet
    // zegt de telefoon dat hij online is.
    lastOk: store.get('lastOk', 0),
    reachable: true,
    // Hoeveel andere deurtelefoons er vanavond scannen (uit het manifest).
    otherDevices: store.get('otherDevices', 0),
    // Wat de server na het synchroniseren anders zag: gasten die hier
    // binnenkwamen terwijl hun kaartje al gebruikt was. Blijft staan tot
    // iemand op OK tikt, ook als de app tussendoor dichtgaat.
    conflicts: store.get('conflicts', []),

    /*
     * De hoofdscanner en de hulpscanners (docs/17-hoofdtoestel.md). Per avond
     * mag één toestel ook zonder verbinding scannen; de andere vragen het bij
     * elke scan aan de site. Wat de site zegt, komt mee met het manifest, de
     * hartslag en elk antwoord op een scan.
     */
    role: store.get('door', {}).role || '',
    mainSeq: store.get('door', {}).mainSeq || 0,
    main: store.get('door', {}).main || null,
    acknowledged: Boolean(store.get('door', {}).acknowledged),
    deviceId: store.get('door', {}).deviceId || 0,
    // De hulpscanners volgens de laatste hartslag, en wie nog erkend moet worden.
    helpers: [],
    ackPending: [],
    ackNow: false,
    known: new Set(store.get('knownHelpers', [])),
    hbSince: store.get('hbSince', ''),
    hbEvery: 10,
    handoverAck: 0,
    // Een overname zonder internet die de site nog niet kent.
    takeover: store.get('takeover', null),
    // "Is dit nog de hoofdscanner van vanavond?" Nee: tot het volgende
    // contact met de site gedraagt dit toestel zich als hulpscanner.
    actAsHelper: false,
    // Zelf scannen op eigen risico: een hulpscanner die stilligt, beslist na
    // een bevestiging toch zelf, tot de hoofdscanner weer bereikbaar is.
    ownRisk: false,
    confirmedAt: store.get('confirmedAt', 0),
    lastScanAt: store.get('lastScanAt', 0),
    // Een korte melding in de statusregel ("Telefoon kassa scant mee").
    notice: null,
  };

  const el = (id) => document.getElementById(id);
  /*
   * Bij een fout van de server het antwoord meesturen, zodat de scanner kan
   * zeggen wat er werkelijk aan de hand is ("net uitverkocht") in plaats van
   * alleen dat het niet lukte.
   *
   * Met een tijdslimiet waar het ertoe doet: een hulpscanner wacht hooguit
   * drie seconden op de site, de hoofdscanner anderhalve en beslist daarna
   * zelf.
   */
  const api = (path, options = {}, timeout = 0) => {
    const controller = timeout ? new AbortController() : null;
    const timer = controller ? setTimeout(() => controller.abort(), timeout) : null;

    return fetch(API + path, {
      ...options,
      signal: controller ? controller.signal : undefined,
      headers: {
        'Authorization': 'Bearer ' + state.token,
        'Content-Type': 'application/json',
        // Versie 3 van de API: dit toestel doet mee met de hoofdscanner.
        'X-Smoothentree-Api': '3',
        'X-Smoothentree-Client': 'webapp/' + VERSION,
        ...(options.headers || {}),
      },
    }).then(async (r) => {
      if (r.ok) {
        contact();
        return r.json();
      }

      const body = await r.json().catch(() => ({}));
      const error = new Error('HTTP ' + r.status);
      error.body = body;

      throw error;
    }).finally(() => { if (timer) clearTimeout(timer); });
  };

  /*
   * De site antwoordde. Wie na de vraag "nog de hoofdscanner?" nee zei, is
   * daarna weer wat de site zegt; de telling van de half uur begint opnieuw.
   */
  function contact() {
    state.reachable = true;
    state.lastOk = Date.now();
    store.set('lastOk', state.lastOk);
    state.actAsHelper = false;
  }

  const nowSql = () => new Date().toISOString().slice(0, 19).replace('T', ' ');

  function notify(text) {
    state.notice = { text, until: Date.now() + 6000 };
    renderStatus();
    setTimeout(renderStatus, 6100);
  }

  const setStatus = (text) => { el('status').textContent = text; };

  /*
   * Een regel in een lijst: vetgedrukt, een grijze regel eronder en een
   * label rechts. Alles met textContent: namen van gasten, titels en
   * kaartsoorten komen van buiten, en horen nooit als HTML in de pagina.
   */
  function listRow(title, sub, badge) {
    const li = document.createElement('li');
    const box = document.createElement('div');
    const strong = document.createElement('strong');
    const muted = document.createElement('div');
    const label = document.createElement('span');
    strong.textContent = title;
    muted.className = 'muted';
    muted.textContent = sub;
    label.className = 'badge';
    label.textContent = badge;
    box.append(strong, muted);
    li.append(box, label);

    return li;
  }
  const setNet = () => { el('net').classList.toggle('online', navigator.onLine && state.reachable); };
  // Tijden in de taal van de site, niet die van de telefoon: anders staat er
  // "10:47 PM" midden in een Nederlandse zin.
  const LOCALE = document.documentElement.lang || undefined;
  const hm = (date) => date.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' });

  /*
   * De statusregel onder de knoppen. Met verbinding: wanneer er voor het laatst
   * bijgewerkt is. Zonder: sinds wanneer niet meer, en hoeveel scans er
   * wachten. Juist offline is die tijd wat de bardienst wil weten, en vroeger
   * verdween hij op dat moment.
   *
   * Staan er vanavond meer telefoons aan de deur, dan zegt de regel boven de
   * camera dat ze elkaar nu niet zien.
   */
  async function renderStatus() {
    renderRole();
    const waiting = (await getAll('outbox')).length;
    const queued = waiting ? (1 === waiting ? T.queuedOne : waiting + ' ' + T.queued) : '';
    const online = navigator.onLine && state.reachable;
    let text;

    if (online) {
      text = state.lastOk ? T.synced + ' ' + new Date(state.lastOk).toLocaleTimeString(LOCALE) : '';
      if (queued) text = text ? text + '. ' + queued : queued;
    } else if (state.lastOk) {
      text = T.offlineSince.replace('%s', hm(new Date(state.lastOk)));
      if (queued) text += '. ' + queued;
    } else {
      text = queued || T.offline;
    }

    if (state.notice && Date.now() < state.notice.until) text = [state.notice.text, text].filter(Boolean).join(' ');

    setStatus(text);
    setNet();

    /*
     * Boven de camera, zonder verbinding: op een hulpscanner dat gasten nu
     * bij de hoofdscanner moeten scannen, op de hoofdscanner dat de
     * hulpscanners stilliggen. Met één telefoon niets: dan verandert er aan
     * de deur niets.
     */
    const warn = el('offlineWarn');
    let warning = '';

    if (!online) {
      if (actsAsHelper()) {
        if (!state.ownRisk) warning = mainName() ? T.helperOffline.replace('%s', mainName()) : T.noConnMain;
      } else if (isMain() && state.helpers.some((h) => h.active)) {
        warning = T.mainOfflineWarn;
      } else if (!state.role && state.otherDevices > 0) {
        warning = OFFLINE_WARN;
      }
    }

    warn.textContent = warning || OFFLINE_WARN;
    warn.hidden = !warning;
  }

  // De waarschuwing zoals hij in de pagina staat, voor een site zonder rollen.
  const OFFLINE_WARN = el('offlineWarn').textContent;

  // ---- conflicten -----------------------------------------------------------
  /*
   * Twee telefoons zonder verbinding weten niet van elkaar. Lieten ze allebei
   * dezelfde gast binnen, dan hoort de telefoon die als tweede synchroniseert
   * het van de server, met de naam, en hoe laat en op welk toestel die gast al
   * binnen was. Hetzelfde als het kaartje intussen terugbetaald was.
   */
  function conflictReason(r) {
    const ticket = r.ticket || {};

    if ('duplicate' === r.result) {
      const at = asDate(ticket.checked_in_at);

      return T.alreadyInOn.replace('%1$s', at ? hm(at) : '?').replace('%2$s', ticket.checked_in_device || '?');
    }

    if ('cancelled' === r.result) return 'refunded' === ticket.status ? T.refunded : T.ticketCancelled;

    return T[r.result] || T.invalid;
  }

  function renderConflicts() {
    const list = el('conflictList');
    list.replaceChildren();

    for (const conflict of state.conflicts) {
      const li = document.createElement('li');
      const name = document.createElement('strong');
      const why = document.createElement('div');
      name.textContent = conflict.name || '?';
      why.className = 'muted';
      why.textContent = conflict.why;
      li.append(name, why);
      list.appendChild(li);
    }

    el('conflictPanel').hidden = 0 === state.conflicts.length;
  }

  function addConflict(r) {
    if (state.conflicts.some((c) => c.id === r.client_scan_id)) return;

    const name = r.ticket ? r.ticket.name : '';
    const why = conflictReason(r);

    state.conflicts.push({ id: r.client_scan_id, name, why });
    store.set('conflicts', state.conflicts);
    renderConflicts();

    // Terugdraaien kan dan niet meer: de binnenkomst die telt is die van het
    // andere toestel, en die hoort deze telefoon niet ongedaan te maken.
    if (lastAdmission && lastAdmission.clientScanId === r.client_scan_id) {
      lastAdmission = null;
      el('undoBtn').hidden = true;
    }

    // Was dit de scan van zojuist (met verbinding, maar de lijst op dit
    // toestel was nog niet bijgewerkt), dan staat de gast waarschijnlijk nog
    // aan de deur: dan alsnog rood, met de reden erbij.
    if (lastScan && lastScan.id === r.client_scan_id && Date.now() - lastScan.at < 10000) {
      showVerdict('bad', name, why, r.ticket ? r.ticket.seat : '');
    } else if (navigator.vibrate) {
      navigator.vibrate([80, 60, 80]);
    }
  }

  function showVerdict(kind, who, why, seat) {
    const v = el('verdict');
    v.className = 'show ' + (kind === 'ok' ? 'ok' : kind === 'warn' ? 'warn' : 'bad');
    el('vMark').textContent = kind === 'ok' ? '✓' : kind === 'warn' ? '!' : '✕';
    el('vWho').textContent = who || '';
    // Bij genummerde plaatsen: waar de gast heen moet.
    const seatEl = el('vSeat');
    if (seatEl) seatEl.textContent = seat || '';
    el('vWhy').textContent = why || '';
    if (navigator.vibrate) navigator.vibrate(kind === 'ok' ? 60 : [80, 60, 80]);
    clearTimeout(showVerdict.timer);
    showVerdict.timer = setTimeout(hideVerdict, kind === 'ok' ? 1400 : 3200);
  }

  /*
   * De laatst gelezen code, en tot wanneer de camera die negeert. Na het
   * groene scherm houdt de gast zijn telefoon vaak nog omhoog; zonder dit
   * leest de camera dezelfde QR meteen opnieuw en staat er rood "al gescand".
   * Zolang dezelfde code in beeld blijft, schuift de grens op; pas als hij
   * 4 seconden weg is geweest, telt hij weer.
   */
  const REPEAT_MS = 4000;
  const repeat = { value: '', until: 0 };

  const hideVerdict = () => {
    el('verdict').className = '';
    repeat.until = Date.now() + REPEAT_MS;
  };

  /*
   * De laatste binnenlating terugdraaien.
   *
   * Aan de deur gebeurt het: je scant de telefoon van de verkeerde persoon, of
   * iemand houdt zijn scherm voor terwijl hij nog buiten staat te wachten.
   * Zonder deze knop staat die gast op "al gescand" en klopt de teller niet.
   *
   * Staat de scan nog in de wachtrij, dan is hij zo weg. Is hij al verstuurd,
   * dan gaat het via de server. Met dank aan de eerste keer, want daarvoor was
   * er wel een eindpunt maar niets dat het gebruikte.
   */
  let lastAdmission = null;
  // De laatste scan, binnengelaten of niet: om te zien of een antwoord van de
  // server nog over de gast gaat die nu voor de deur staat.
  let lastScan = null;

  async function undoLast() {
    if (!lastAdmission) return;

    const { code, clientScanId } = lastAdmission;
    let { ticketId } = lastAdmission;

    // Is de scan net onderweg naar de site, dan eerst dat afwachten. Anders
    // haalt deze telefoon hem uit de wachtrij terwijl de site hem toch
    // verwerkt: op de site binnen, op het toestel niet.
    await flushIdle();

    const queued = (await getAll('outbox')).some((row) => row.client_scan_id === clientScanId);

    // Een kaartje dat net gekocht was (oranje) stond nog niet in de lijst,
    // dus zonder id. Na het synchroniseren staat het er wel: opzoeken op de
    // code, en zo nodig de lijst eerst bijwerken.
    if (!queued && !ticketId && navigator.onLine) {
      let known = await getOne('tickets', code);
      if (!known) {
        try { await pull(); } catch {}
        known = await getOne('tickets', code);
      }
      ticketId = known ? Number(known.id) || 0 : 0;
    }

    let ok = false;

    if (queued) {
      await tx('outbox', 'readwrite', (store) => store.delete(clientScanId));
      ok = true;
    } else if (navigator.onLine && ticketId) {
      try {
        const data = await api('/undo', { method: 'POST', body: JSON.stringify({ ticket_id: ticketId }) });
        ok = Boolean(data.ok);
      } catch (error) {
        ok = false;
      }
    }

    if (!ok) {
      setStatus(T.undoFailed);

      return;
    }

    state.scannedHere.delete(code);
    store.set('scannedHere', [...state.scannedHere]);

    const ticket = await getOne('tickets', code);

    if (ticket) {
      ticket.status = 'valid';
      ticket.checked_in_at = null;
      await putAll('tickets', [ticket]);
    }

    state.counts.checked_in = Math.max(0, state.counts.checked_in - 1);
    updateCount();
    lastAdmission = null;
    el('undoBtn').hidden = true;
    hideVerdict();
    setStatus(T.undone);
  }
  el('vClose').addEventListener('click', hideVerdict);

  const updateCount = () => {
    el('count').textContent = state.counts.total
      ? state.counts.checked_in + ' / ' + state.counts.total
      : '';
  };

  // ---- beslissen ----------------------------------------------------------
  // Dit is de kern: volledig lokaal, zonder netwerk. Pas daarna gaat de scan
  // naar de outbox om bij gelegenheid verstuurd te worden.
  async function decide(payload) {
    const dot = payload.lastIndexOf('.');
    const code = normalize(dot > 0 ? payload.slice(0, dot) : payload);
    const signature = dot > 0 ? payload.slice(dot + 1).toUpperCase() : '';

    if (signature && state.secret) {
      const expected = await sign(code, state.secret);
      if (expected !== signature) return { kind: 'bad', key: 'unsigned', code };
    }

    const known = await getOne('tickets', code);

    // Een kaartje van een andere avond. Dat kan: het toestel bewaart de lijst
    // van elke avond die het gescand heeft. Aan de deur is dat een ander
    // antwoord dan "onbekend": deze gast heeft wel een kaartje, maar niet voor
    // vanavond.
    if (known && known.event_id && String(known.event_id) !== String(state.eventId)) {
      return { kind: 'bad', key: 'wrong_event', code, ticket: known };
    }

    if (state.scannedHere.has(code)) {
      // Dit toestel heeft hem vanavond zelf al binnengelaten. De naam en het
      // tijdstip horen er ook dan bij te staan: juist dit is het geval waarin
      // de bardienst moet kunnen zien of het dezelfde gast is die nog een keer
      // zijn telefoon voorhoudt, of een schermafbeelding die rondgaat.
      return { kind: 'bad', key: 'duplicate', code, ticket: known };
    }

    const ticket = known;

    if (!ticket) {
      // Handtekening klopt maar het kaartje staat nog niet in de lijst: net
      // online gekocht. Binnenlaten, en bij de volgende sync komt het goed.
      if (signature && state.secret) return { kind: 'warn', key: 'ok', code, fresh: true };
      return { kind: 'bad', key: 'invalid', code };
    }

    if (ticket.status === 'used') return { kind: 'bad', key: 'duplicate', code, ticket };
    if (ticket.status === 'pending') return { kind: 'bad', key: 'not_paid', code, ticket };
    if (ticket.status !== 'valid') return { kind: 'bad', key: 'cancelled', code, ticket };

    return { kind: 'ok', key: 'ok', code, ticket };
  }

  /**
   * Waarom iemand niet naar binnen mag.
   *
   * Bij een dubbele scan staat het tijdstip erbij. Twee minuten geleden is
   * meestal dezelfde gast die zijn telefoon nog een keer voorhoudt; een uur
   * geleden is een schermafbeelding die rondgaat. Dat verschil moet de
   * bardienst zelf kunnen zien.
   */
  function reason(verdict) {
    const at = 'duplicate' === verdict.key && verdict.ticket ? asDate(verdict.ticket.checked_in_at) : null;

    return at
      ? T.duplicateAt.replace('%s', hm(at))
      : T[verdict.key];
  }

  /**
   * De server schrijft tijden als "2026-09-04 18:12:03" in UTC. Chrome leest
   * dat als lokale tijd, en dan staat er in de zomer twee uur naast wat er
   * werkelijk gebeurd is. Daarom de T en de Z erbij. Wat het toestel zelf heeft
   * genoteerd is al ISO en blijft zoals het is.
   */
  function asDate(value) {
    if (!value) return null;

    const raw = String(value);
    const at = new Date(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(raw) ? raw.replace(' ', 'T') + 'Z' : raw);

    return isNaN(at.getTime()) ? null : at;
  }

  /*
   * Een scan. Een code die niet leesbaar of niet van deze zaal is, gaat
   * nergens naartoe: anders zou elke mislezing van de camera de wachtrij
   * vullen.
   *
   * Een hulpscanner vraagt het de site en beslist nooit zelf. De hoofdscanner
   * met hulpscanners vraagt het eerst ook de site (hooguit anderhalve
   * seconde), zodat hij en een hulpscanner nooit tegelijk hetzelfde kaartje
   * binnenlaten; komt er geen antwoord, dan beslist hij zelf, zoals een
   * telefoon alleen aan de deur altijd doet.
   */
  async function handleScan(payload) {
    const verdict = await decide(payload);

    if (verdict.key === 'invalid' || verdict.key === 'unsigned') {
      showVerdict('bad', '', reason(verdict), '');

      return;
    }

    if (!(await stillMain())) {
      state.actAsHelper = true;
      renderRole();
      renderStatus();
    }
    state.lastScanAt = Date.now();
    store.set('lastScanAt', state.lastScanAt);

    const clientScanId = crypto.randomUUID();

    if (actsAsHelper()) {
      const data = navigator.onLine ? await ask(payload, clientScanId, state.ownRisk ? 1500 : 3000) : null;
      const result = data ? ((data.results || [])[0] || {}).result : '';

      // Op eigen risico: ligt de hoofdscanner stil of is er geen antwoord,
      // dan beslist deze telefoon zelf, en gaat de scan in de wachtrij. Een
      // dubbele toelating wordt bij het versturen een conflict.
      if (state.ownRisk && (!data || 'main_unreachable' === result)) {
        await localScan(payload, verdict, clientScanId);

        return;
      }

      // Geen antwoord: niet binnenlaten en niets bewaren. De hoofdscanner
      // weet dan niet van deze gast, dus mag deze telefoon niet beslissen,
      // tenzij de deur bewust kiest voor zelf scannen.
      if (!data) {
        showVerdict('bad', '', mainName() ? T.noConnHelper.replace('%s', mainName()) : T.noConnMain, '');
        renderRole();

        return;
      }

      await siteVerdict(data, payload, clientScanId);

      return;
    }

    if (isMain() && state.helpers.length && navigator.onLine) {
      const data = await ask(payload, clientScanId, 1500);

      if (data) {
        await siteVerdict(data, payload, clientScanId);

        return;
      }
    }

    await localScan(payload, verdict, clientScanId);
  }

  /** De site vragen, met één scan; null als er geen antwoord kwam. */
  async function ask(payload, clientScanId, timeout) {
    try {
      const data = await api('/scans', {
        method: 'POST',
        body: JSON.stringify({
          event_id: state.eventId,
          mode: 'ask',
          scans: [{ client_scan_id: clientScanId, code: payload, scanned_at: nowSql(), offline: false }],
        }),
      }, timeout);

      applyDoor(data);

      return data;
    } catch (error) {
      if (!error.body) {
        state.reachable = false;
        renderStatus();
      }

      return null;
    }
  }

  /** Het antwoord van de site in beeld, en op dit toestel bijgewerkt. */
  async function siteVerdict(data, payload, clientScanId) {
    const r = (data.results || [])[0] || {};
    const ticket = r.ticket || null;
    const dot = payload.lastIndexOf('.');
    const code = ticket ? ticket.code : normalize(dot > 0 ? payload.slice(0, dot) : payload);

    if (data.counts) {
      state.counts = data.counts;
      updateCount();
    }

    if (ticket) {
      const known = await getOne('tickets', ticket.code);
      await putAll('tickets', [{ ...(known || {}), ...ticket }]);
    }

    lastScan = { id: clientScanId, at: Date.now() };

    if ('ok' === r.result) {
      showVerdict('ok', ticket ? ticket.name : '', '', ticket ? ticket.seat : '');
      state.scannedHere.add(code);
      store.set('scannedHere', [...state.scannedHere]);
      lastAdmission = { code, ticketId: ticket ? ticket.id : 0, clientScanId };
      el('undoBtn').hidden = false;

      return;
    }

    // Niet binnen. Bij "al binnen" met de tijd en het toestel erbij; bij
    // een hoofdscanner zonder verbinding wat de site daarover zegt.
    const why = ['duplicate', 'cancelled'].includes(r.result) ? conflictReason(r) : (r.message || T[r.result] || T.invalid);
    showVerdict('bad', ticket ? ticket.name : '', why, ticket ? ticket.seat : '');
  }

  /** Zelf beslissen op de eigen lijst, en de scan in de wachtrij. */
  async function localScan(payload, verdict, clientScanId) {
    const name = verdict.ticket ? verdict.ticket.name : '';
    const seat = verdict.ticket ? verdict.ticket.seat : '';

    showVerdict(verdict.kind, name, verdict.kind === 'ok' ? '' : reason(verdict), seat);

    // De teller en de status op het toestel horen alleen te bewegen als er
    // werkelijk iemand naar binnen gaat. Dat ging eerder mis: ook een tweede
    // scan van dezelfde gast, en zelfs een terugbetaald kaartje, werd hier als
    // binnen geteld. Aan de deur zag je dan meer mensen binnen dan er waren.
    // Op de sleutel en niet op de kleur: een kaartje dat net na de laatste
    // synchronisatie is gekocht komt als oranje binnen, maar die gast gaat wel
    // naar binnen en telt dus mee.
    const admitted = verdict.key === 'ok';

    if (admitted) {
      state.scannedHere.add(verdict.code);
      store.set('scannedHere', [...state.scannedHere]);

      if (verdict.ticket) {
        verdict.ticket.status = 'used';
        verdict.ticket.checked_in_at = new Date().toISOString();
        await putAll('tickets', [verdict.ticket]);
      }

      state.counts.checked_in += 1;
      updateCount();
    }

    // Een geweigerde scan gaat wél naar de server: dat een terugbetaald
    // kaartje aan de deur is aangeboden, wil je terug kunnen zien.
    await putAll('outbox', [{
      client_scan_id: clientScanId,
      // Bij welke avond deze scan hoort. Kiest iemand met wachtende scans een
      // andere avond, dan gaan deze nog steeds onder de goede avond naar de site.
      event_id: state.eventId,
      code: payload,
      scanned_at: nowSql(),
      offline: !(navigator.onLine && state.reachable),
      // Of deze telefoon de gast binnenliet. Zegt de server daarna dat het
      // kaartje al gebruikt was, dan is dat een conflict dat de deur moet zien.
      admitted,
    }]);

    lastScan = { id: clientScanId, at: Date.now() };

    // Wat er terug te draaien valt: alleen de laatste, en alleen als er
    // werkelijk iemand naar binnen ging.
    lastAdmission = admitted
      ? { code: verdict.code, ticketId: verdict.ticket ? verdict.ticket.id : 0, clientScanId }
      : null;

    if (admitted) el('undoBtn').hidden = false;

    flush();
  }

  // ---- synchroniseren -----------------------------------------------------
  let flushing = false;
  // Een scan die binnenkomt terwijl er al gesynchroniseerd wordt, wachtte
  // vroeger op de volgende ronde, een halve minuut later. Op een trage site
  // kreeg de deur dan pas veel te laat te horen dat de gast al binnen was.
  // Nu volgt er meteen een tweede ronde.
  let flushAgain = false;
  async function flush() {
    if (!state.token || !state.eventId) return;

    if (flushing) {
      flushAgain = true;

      return;
    }

    if (!navigator.onLine) {
      state.reachable = false;
      renderStatus();

      return;
    }

    flushing = true;

    try {
      // Eerst een overname melden die zonder internet gebeurde: de site
      // beslist of dit toestel nog hoofdscanner is, en daarna pas de scans.
      await reportTakeover();

      // Per avond versturen: een scan van een vorige avond die nog wachtte,
      // hoort niet onder de avond van nu (dan zou hij "andere avond" krijgen).
      const pending = await getAll('outbox');
      const perEvent = new Map();
      for (const row of pending) {
        const { event_id: eventId, ...scan } = row;
        const key = eventId || state.eventId;
        if (!perEvent.has(key)) perEvent.set(key, []);
        perEvent.get(key).push(scan);
      }

      // De avond van nu eerst: een oude stapel die blijft haperen, mag de
      // scans van vanavond niet ophouden.
      const order = [...perEvent.keys()].sort((a, b) => (String(b) === String(state.eventId)) - (String(a) === String(state.eventId)));

      for (const eventId of order) {
        const scans = perEvent.get(eventId);
        const current = String(eventId) === String(state.eventId);
        let res;
        try {
          res = await api('/scans', {
            method: 'POST',
            body: JSON.stringify({ event_id: eventId, scans }),
          });
        } catch (error) {
          // Mag dit toestel niet meer bij die oude avond (de beheerder heeft
          // het aan een andere avond gekoppeld), dan komen deze scans nooit
          // meer aan. Weggooien in plaats van elke keer opnieuw proberen.
          if (!current && error.message === 'HTTP 403') {
            for (const scan of scans) await del('outbox', scan.client_scan_id);
            continue;
          }
          throw error;
        }
        for (const r of res.results || []) {
          // Een conflict van een vorige avond staat al in de gastenlijst; aan
          // de deur van vanavond zou het alleen verwarren.
          if (r.conflict && current) addConflict(r);
          await del('outbox', r.client_scan_id);
        }
        if (res.counts && current) { state.counts = res.counts; updateCount(); }
      }
      await pull();
    } catch (e) {
      state.reachable = false;
    } finally {
      flushing = false;
      renderStatus();

      if (flushAgain) {
        flushAgain = false;
        if (state.reachable) flush();
      }

      if (!flushing) flushWaiters.splice(0).forEach((resolve) => resolve());
    }
  }

  // Wie wacht tot er niet meer gesynchroniseerd wordt (ongedaan maken).
  const flushWaiters = [];
  const flushIdle = () => new Promise((resolve) => {
    if (!flushing) resolve();
    else flushWaiters.push(resolve);
  });

  async function pull(extras = true) {
    /*
     * Alleen de wijzigingen ophalen als er ook iets is om bij te werken.
     *
     * Een telefoon kan zijn opslag kwijtraken (Safari ruimt op, iemand wist de
     * websitegegevens) terwijl het tijdstip van de laatste synchronisatie
     * gewoon blijft staan. Dan zou de scanner alleen naar wijzigingen vragen,
     * niets terugkrijgen, en met een lege lijst aan de deur staan.
     *
     * Een grote avond komt in stukken (more). Waar het bladeren is, wordt na
     * elk stuk bewaard, zodat een verbinding die halverwege wegvalt daarna
     * verder gaat waar hij was.
     */
    const stored = (await getAll('tickets')).length;
    let since = state.lastSync && stored > 0 ? state.lastSync : '';
    let afterId = since ? Number(state.lastAfterId) || 0 : 0;
    let data = null;

    for (let page = 0; page < 100; page++) {
      let path = '/manifest?event_id=' + state.eventId;
      if (since) path += '&updated_since=' + encodeURIComponent(since) + (afterId ? '&after_id=' + afterId : '');

      data = await api(path);

      if (data.tickets && data.tickets.length) await putAll('tickets', data.tickets);

      // next_since loopt een minuut achter op de servertijd, zodat een
      // kaartje dat tijdens de vorige query gewijzigd werd alsnog meekomt.
      since = data.next_since || data.server_time;
      afterId = Number(data.next_after_id) || 0;
      state.lastSync = since;
      state.lastAfterId = afterId;
      store.set('lastSync', since);
      store.set('lastAfterId', afterId);

      if (!data.more) break;
    }

    if (data.secret) { state.secret = data.secret; store.set('secret', data.secret); }
    if (data.types) { state.types = data.types; store.set('types', data.types); }

    if (data.event) {
      state.counts = { total: data.event.total, checked_in: data.event.checked_in };
      updateCount();
      // De naam komt uit het manifest en niet uit de knop waarop getikt is,
      // zodat hij er na het herstarten van de app ook staat. Wie de app na een
      // uur weer openklapt moet meteen zien welke avond erin zit.
      if (data.event.title) { el('eventName').textContent = data.event.title; store.set('eventTitle', data.event.title); }
    }

    if (typeof data.other_devices === 'number') {
      state.otherDevices = data.other_devices;
      store.set('otherDevices', data.other_devices);
    }

    state.reachable = true;
    state.lastOk = Date.now();
    store.set('lastOk', state.lastOk);

    applyDoor(data);

    if (extras) loadDoorPayments().catch(() => {});
  }

  // ---- hoofdscanner en hulpscanners ------------------------------------------
  /*
   * docs/17-hoofdtoestel.md. De site zegt wie de hoofdscanner is; het
   * volgnummer hoogt op bij elke wissel. Komt een oude hoofdscanner terug, dan
   * ziet hij aan het antwoord dat hij hulpscanner is geworden: hij levert zijn
   * wachtrij af en beslist niet meer zelf.
   */
  const isMain = () => 'main' === state.role || Boolean(state.takeover);
  const actsAsHelper = () => state.actAsHelper || ('helper' === state.role && !state.takeover);
  const mainName = () => (state.main && Number(state.main.device_id) !== Number(state.deviceId) ? state.main.name : '');
  const currentOutbox = async () => (await getAll('outbox'))
    .filter((row) => String(row.event_id || state.eventId) === String(state.eventId)).length;

  function saveDoor() {
    store.set('door', {
      role: state.role,
      mainSeq: state.mainSeq,
      main: state.main,
      acknowledged: state.acknowledged,
      deviceId: state.deviceId,
    });
  }

  function applyDoor(data) {
    if (!data || 'string' !== typeof data.role) return;

    // Een overname zonder internet die de site nog niet kent: dit toestel
    // blijft hoofdscanner tot het antwoord op die melding.
    if (state.takeover && 'main' !== data.role) {
      renderRole();

      return;
    }

    const before = state.role;
    state.role = data.role;
    state.mainSeq = Number(data.main_seq) || 0;
    state.main = data.main || null;
    state.acknowledged = Boolean(data.acknowledged);
    if (data.device && data.device.id) state.deviceId = Number(data.device.id);
    saveDoor();

    // Zelf scannen duurt tot de hoofdscanner weer bereikbaar is; daarna
    // vraagt deze telefoon het weer bij elke scan aan de site.
    if (state.ownRisk && ('main' === data.role || (state.main && state.main.reachable))) {
      state.ownRisk = false;
      notify(T.ownRiskEnd.replace('%s', state.main ? state.main.name : '?'));
    }

    if ('main' === before && 'helper' === data.role) {
      // Gewisseld: overdracht, overname of de beheerder. Wat nog wacht, gaat
      // alsnog naar de site; die neemt het aan, de gasten zijn binnen.
      state.helpers = [];
      state.ackPending = [];
      notify(T.nowHelper.replace('%s', state.main ? state.main.name : '?'));
      flush();
    }

    renderRole();

    if ('main' === data.role && 'main' !== before) scheduleHeartbeat(0);

    pollWhileWaiting();
  }

  /*
   * De regel boven de camera: wat dit toestel is, en op een hulpscanner of
   * hij nu mag scannen. Oranje als er gewacht moet worden.
   */
  function renderRole() {
    const line = el('roleLine');
    const button = el('becomeMainBtn');
    const own = el('ownRiskBtn');

    if (!state.role) {
      line.hidden = true;
      button.hidden = true;
      own.hidden = true;

      return;
    }

    const name = state.main ? state.main.name : '?';
    let text;
    let wait = false;
    // Stil omdat de hoofdscanner of deze telefoon geen verbinding heeft: dan
    // mag de deur kiezen voor zelf scannen. Niet bij wachten op erkenning,
    // want dan is de hoofdscanner er en duurt het een paar seconden.
    let offline = false;

    if (state.ownRisk && actsAsHelper()) {
      text = T.roleOwnRisk;
      wait = true;
    } else if (state.actAsHelper) {
      text = T.noConnMain;
      wait = true;
      offline = true;
    } else if (isMain()) {
      // Alleen wie de laatste minuten iets liet horen; een telefoon die net
      // dicht ging, scant niet mee.
      const active = state.helpers.filter((h) => h.active).length;
      text = active ? T.roleMainHelpers.replace('%d', active) : T.roleMain;
    } else if (!state.main || !state.main.reachable) {
      text = T.mainOfflineLine.replace('%s', name);
      wait = true;
      offline = true;
    } else if (!(navigator.onLine && state.reachable)) {
      // Zelf geen verbinding: de regel erboven zegt het al, hier alleen de
      // rol en de knop.
      text = T.roleHelper.replace('%s', name);
      offline = true;
    } else if (!state.acknowledged) {
      text = T.waitAck.replace('%s', name);
      wait = true;
    } else {
      text = T.roleHelper.replace('%s', name);
    }

    line.textContent = text;
    line.classList.toggle('wait', wait);
    line.hidden = false;
    button.hidden = isMain();
    own.hidden = !offline || state.ownRisk;
  }

  /*
   * Zelf scannen op eigen risico (Herjan, 26-11-2026). Een hulpscanner ligt
   * stil zolang de hoofdscanner geen verbinding heeft. Wie dat aan de deur
   * niet wil, kiest er bewust voor: dan beslist deze telefoon zelf, met de
   * kans dat een kaartje twee keer binnenkomt. Dat is achteraf te zien,
   * want de scans gaan naar de site en een dubbele toelating wordt daar een
   * conflict in de gastenlijst.
   */
  async function chooseOwnRisk() {
    if (!(await question(T.ownRiskQ, T.ownRiskYes, T.cancel))) return;

    state.ownRisk = true;
    // De statusregel ververst ook de rol en de regel erboven.
    renderStatus();
  }

  /*
   * Een hulpscanner die moet wachten (nog niet erkend, of de hoofdscanner
   * zonder verbinding), kijkt om de drie seconden of hij weer mag. Zo gaat
   * hij vanzelf weer door.
   */
  let pollTimer = null;
  function pollWhileWaiting() {
    clearTimeout(pollTimer);

    if (isMain() || 'helper' !== state.role || !state.eventId) return;
    if (state.acknowledged && state.main && state.main.reachable) return;

    pollTimer = setTimeout(() => {
      pull(false).catch(() => {
        state.reachable = false;
        renderStatus();
        pollWhileWaiting();
      });
    }, 3000);
  }

  /*
   * De hartslag van de hoofdscanner: elke twee seconden als er hulpscanners
   * zijn, anders om de tien (de site zegt hoe vaak). Met het aantal scans dat
   * nog wacht: zolang dat er meer dan nul zijn, liggen de hulpscanners stil.
   * Terug komen de hulpscanners (een nieuwe wordt in de volgende hartslag
   * vanzelf erkend) en de kaartjes die intussen veranderden.
   */
  let hbTimer = null;
  let hbBusy = false;

  function scheduleHeartbeat(ms) {
    clearTimeout(hbTimer);

    if (!isMain() || !state.eventId || !state.token) return;

    hbTimer = setTimeout(heartbeat, undefined === ms ? state.hbEvery * 1000 : ms);
  }

  async function heartbeat() {
    if (hbBusy) return;

    if (!navigator.onLine) {
      scheduleHeartbeat();

      return;
    }

    hbBusy = true;
    let next;

    try {
      await reportTakeover();

      if ('main' !== state.role) return;

      const body = {
        event_id: state.eventId,
        main_seq: state.mainSeq,
        outbox: await currentOutbox(),
        since: state.hbSince || state.lastSync,
        acknowledge: state.ackPending,
      };

      if (state.handoverAck) body.handover_ack = state.handoverAck;
      state.handoverAck = 0;

      const data = await api('/heartbeat', { method: 'POST', body: JSON.stringify(body) }, 5000);

      state.hbSince = data.next_since || '';
      store.set('hbSince', state.hbSince);
      state.hbEvery = Number(data.next_heartbeat) || 10;

      if (data.admissions && data.admissions.length) await putAll('tickets', data.admissions);
      if (data.counts) {
        state.counts = data.counts;
        updateCount();
      }

      updateHelpers(data.helpers || []);
      applyDoor(data);

      if (data.more) pull(false).catch(() => {});

      // Een ander toestel wil hoofdscanner worden: eerst de eigen wachtrij
      // afleveren, dan meteen bevestigen.
      if ('main' === state.role && data.handover) {
        await flushIdle();
        await flush();
        await flushIdle();

        if (0 === (await currentOutbox())) {
          state.handoverAck = Number(data.handover.id);
          next = 0;
        }
      }

      if (state.ackNow) {
        state.ackNow = false;
        next = 0;
      }
    } catch (error) {
      state.reachable = false;
    } finally {
      hbBusy = false;
      renderStatus();
      scheduleHeartbeat(next);
    }
  }

  function updateHelpers(list) {
    const before = state.ackPending.join(',');

    state.helpers = list;
    state.ackPending = list.filter((h) => !h.acknowledged).map((h) => Number(h.device_id));

    for (const helper of list) {
      if (helper.acknowledged && helper.active && !state.known.has(Number(helper.device_id))) {
        state.known.add(Number(helper.device_id));
        notify(T.helperJoined.replace('%s', helper.name));
      }
    }

    store.set('knownHelpers', [...state.known]);

    // Een nieuwe hulpscanner meteen erkennen, niet pas bij de volgende slag.
    if (state.ackPending.length && state.ackPending.join(',') !== before) state.ackNow = true;
  }

  /*
   * Hoofdscanner worden. Is de hoofdscanner bereikbaar, dan draagt hij over
   * zodra hij zijn wachtrij heeft afgeleverd (hooguit tien seconden). Anders,
   * of zonder internet op dit toestel: een waarschuwing, en na ja zelf
   * overnemen (Herjan, 25-11-2026: ook zonder internet).
   */
  async function becomeMain() {
    if (navigator.onLine) {
      notify(T.handoverBusy.replace('%s', state.main ? state.main.name : '?'));

      try {
        const h = await api('/handover', { method: 'POST', body: JSON.stringify({ event_id: state.eventId }) }, 5000);

        if ('pending' === h.status) {
          for (let i = 0; i < 12; i++) {
            await new Promise((resolve) => setTimeout(resolve, 1000));
            const s = await api('/handover?id=' + encodeURIComponent(h.handover_id), {}, 3000);

            if ('pending' !== s.status) {
              Object.assign(h, s);
              break;
            }
          }
        }

        if ('done' === h.status) {
          await pull(false);
          notify(T.handoverDone);

          return;
        }

        if (h.main) state.main = h.main;
        if (undefined !== h.main_seq) state.mainSeq = Number(h.main_seq) || state.mainSeq;
      } catch (error) {
        // Geen antwoord: dan de waarschuwing, en het toestel neemt zelf over.
      }
    }

    const name = state.main ? state.main.name : '?';
    const seen = state.main ? asDate(state.main.last_seen_at) : null;
    const warning = seen
      ? T.takeoverWarn.split('%1$s').join(name).replace('%2$s', hm(seen))
      : T.takeoverWarnNoTime.replace('%s', name);

    if (!(await question(warning, T.takeoverYes, T.cancel))) return;

    state.takeover = {
      event_id: state.eventId,
      known_seq: state.mainSeq,
      taken_at: nowSql(),
      previous_device_id: state.main ? Number(state.main.device_id) : 0,
      confirmed: false,
    };
    store.set('takeover', state.takeover);
    state.actAsHelper = false;
    state.confirmedAt = Date.now();
    store.set('confirmedAt', state.confirmedAt);
    renderRole();
    renderStatus();

    try {
      await reportTakeover();
    } catch (error) {
      // Zonder internet: de site hoort het bij het eerste contact, met de
      // tijd waarop het gebeurde.
    }

    scheduleHeartbeat(0);
  }

  /*
   * Een overname melden. De site is scheidsrechter: kende dit toestel het
   * huidige nummer, dan is het nu hoofdscanner; anders was een ander eerder
   * en wordt dit toestel hulpscanner.
   */
  async function reportTakeover() {
    if (!state.takeover || !navigator.onLine) return;

    if (String(state.takeover.event_id) !== String(state.eventId)) {
      state.takeover = null;
      store.set('takeover', null);

      return;
    }

    const t = await api('/takeover', { method: 'POST', body: JSON.stringify(state.takeover) }, 5000);
    const before = state.role;

    state.takeover = null;
    store.set('takeover', null);
    state.role = 'main' === t.status ? 'main' : 'helper';
    state.mainSeq = Number(t.main_seq) || state.mainSeq;
    state.main = t.main || state.main;
    saveDoor();

    if ('main' === t.status) {
      notify(T.handoverDone);
      if ('main' !== before) scheduleHeartbeat(0);
    } else {
      state.helpers = [];
      notify(T.takeoverLate.replace('%s', state.main ? state.main.name : '?'));
    }

    renderRole();
    pollWhileWaiting();
  }

  /*
   * Vergeten hoofdscanner (Herjan, 25-11-2026): had dit toestel een half uur
   * geen contact met de site en scande het in die tijd niets, dan bij de
   * eerste scan één keer vragen of het nog de hoofdscanner van vanavond is.
   * Zo wordt de telefoon waarmee 's middags getest werd, niet ongemerkt de
   * hoofdscanner van de avond.
   */
  const FORGOTTEN_MS = 30 * 60 * 1000;

  async function stillMain() {
    if (!isMain() || state.actAsHelper || !state.lastOk) return true;

    const quiet = Date.now() - Math.max(state.lastOk, state.lastScanAt || 0, state.confirmedAt || 0);

    if (quiet < FORGOTTEN_MS) return true;

    const yes = await question(T.forgotQ.replace('%s', hm(new Date(state.lastOk))), T.forgotYes, T.forgotNo);

    if (yes) {
      state.confirmedAt = Date.now();
      store.set('confirmedAt', state.confirmedAt);
    }

    return yes;
  }

  /*
   * Een vraag in de pagina, met twee knoppen. Geen confirm() van de browser:
   * die ziet er op elke telefoon anders uit en houdt de camera tegen.
   */
  function question(text, yes, no) {
    return new Promise((resolve) => {
      const panel = el('askPanel');
      el('askText').textContent = text;
      el('askYes').textContent = yes;
      el('askNo').textContent = no;
      panel.hidden = false;
      panel.scrollIntoView({ block: 'center' });

      const done = (answer) => {
        panel.hidden = true;
        el('askYes').onclick = null;
        el('askNo').onclick = null;
        renderRole();
        resolve(answer);
      };

      el('askYes').onclick = () => done(true);
      el('askNo').onclick = () => done(false);
    });
  }

  /*
   * Het scherm aan houden zolang de scanner open is. Een hoofdscanner met
   * een uitgeschakeld scherm geeft geen hartslag, en dan liggen de
   * hulpscanners stil.
   */
  let wakeLock = null;
  async function keepAwake() {
    if (!('wakeLock' in navigator) || el('scanner').hidden || 'visible' !== document.visibilityState) return;

    try {
      if (!wakeLock || wakeLock.released) wakeLock = await navigator.wakeLock.request('screen');
    } catch (error) {
      // Geweigerd (batterijbesparing): dan maar zonder.
    }
  }

  document.addEventListener('visibilitychange', () => {
    if ('visible' !== document.visibilityState) return;

    keepAwake();
    flush();
    scheduleHeartbeat(0);
  });

  // ---- aan de deur betalen na een storing -----------------------------------
  // Gasten die online niet konden betalen door een storing bij de
  // betaaldienst. Hun plek staat vast; de deur int het bedrag. Alleen online,
  // net als verkopen. De knop staat er alleen als er iemand op de lijst staat.
  state.doorPay = [];

  async function loadDoorPayments() {
    if (!navigator.onLine || !state.eventId) return;

    const data = await api('/door-payments?event_id=' + state.eventId);
    state.doorPay = data.orders || [];

    const button = el('doorPayBtn');
    button.hidden = 0 === state.doorPay.length;
    button.textContent = T.doorPay + ' (' + state.doorPay.length + ')';

    if (0 === state.doorPay.length) el('doorPayPanel').hidden = true;
    if (!el('doorPayPanel').hidden) renderDoorPay();
  }

  function renderDoorPay() {
    const list = el('doorPayList');
    list.replaceChildren();

    for (const order of state.doorPay) {
      const li = document.createElement('li');
      const who = document.createElement('div');
      const name = document.createElement('strong');
      const meta = document.createElement('div');
      name.textContent = order.name || '?';
      meta.className = 'muted';
      meta.textContent = order.number + ' · ' + T.doorPayTickets.replace('%d', order.tickets) + ' · ' + order.total;
      who.append(name, meta);

      const buttons = document.createElement('div');
      buttons.className = 'row';
      for (const method of ['cash', 'card']) {
        const b = document.createElement('button');
        b.type = 'button';
        b.textContent = T[method];
        if ('cash' === method) b.className = 'primary';
        b.addEventListener('click', (event) => {
          event.stopPropagation();
          payDoor(order.order_id, method);
        });
        buttons.appendChild(b);
      }

      li.append(who, buttons);
      list.appendChild(li);
    }
  }

  async function payDoor(orderId, method) {
    if (!navigator.onLine) {
      el('doorPayStatus').textContent = T.sellOffline;
      return;
    }

    el('doorPayStatus').textContent = T.sellBusy;

    try {
      const data = await api('/door-payments/pay', {
        method: 'POST',
        body: JSON.stringify({ order_id: orderId, method }),
      });

      state.counts = data.counts;
      updateCount();
      el('doorPayStatus').textContent = T.sellDone.replace('%1$d', data.admitted).replace('%2$s', data.total);
      showVerdict('ok', '', '');
      await pull();
    } catch (error) {
      el('doorPayStatus').textContent = (error.body && error.body.message) || T.sellFailed;
    }
  }

  el('doorPayBtn').addEventListener('click', () => {
    const panel = el('doorPayPanel');
    panel.hidden = !panel.hidden;

    if (!panel.hidden) {
      el('doorPayStatus').textContent = navigator.onLine ? '' : T.sellOffline;
      renderDoorPay();
    }
  });

  // ---- QR lezen -----------------------------------------------------------
  // Twee wegen. Chrome op Android heeft BarcodeDetector ingebouwd: snel, geen
  // download, gebruikt de hardware. Safari op iOS heeft dat niet, en dat is nu
  // net de telefoon die achter de bar ligt. Daar wordt jsQR bijgeladen, dat
  // een frame uit een canvas leest.
  //
  // De bundel is 250 kB en wordt alleen op iOS opgehaald, eenmalig, waarna de
  // service worker hem bewaart.

  function loadScript(src) {
    return new Promise((resolve, reject) => {
      const tag = document.createElement('script');
      tag.src = src;
      tag.onload = resolve;
      tag.onerror = () => reject(new Error('laden mislukt'));
      document.head.appendChild(tag);
    });
  }

  async function makeDecoder(video) {
    if ('BarcodeDetector' in window) {
      try {
        const detector = new BarcodeDetector({ formats: ['qr_code'] });

        return async () => {
          const found = await detector.detect(video);
          return found.length ? found[0].rawValue : null;
        };
      } catch {
        // Sommige browsers melden BarcodeDetector wel maar kunnen geen
        // qr_code; dan alsnog jsQR.
      }
    }

    if (!window.jsQR) {
      setStatus(T.loadingDecoder);
      try {
        await loadScript(JSQR);
      } catch {
        setStatus(T.noDecoder);
        return null;
      }
    }

    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { willReadFrequently: true });

    return async () => {
      // Halveren scheelt driekwart van het werk per frame en QR-codes van
      // 25 modules blijven op die resolutie ruim leesbaar.
      const width = Math.floor(video.videoWidth / 2);
      const height = Math.floor(video.videoHeight / 2);

      if (!width || !height) return null;

      canvas.width = width;
      canvas.height = height;
      context.drawImage(video, 0, 0, width, height);

      const image = context.getImageData(0, 0, width, height);
      const result = window.jsQR(image.data, width, height, { inversionAttempts: 'dontInvert' });

      return result ? result.data : null;
    };
  }

  async function startCamera() {
    let stream;

    // De eerste keer op een toestel vraagt de browser om toestemming, en dan
    // blijft dit hangen tot iemand op ja drukt. Zonder deze regel staart de
    // bardienst naar een zwart vlak zonder te weten waarop hij wacht.
    setStatus(T.startingCamera);
    keepAwake();

    try {
      stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
    } catch { setStatus(T.noCamera); return; }

    const video = el('video');
    video.srcObject = stream;
    // playsinline staat in de HTML: zonder dat opent iOS de video schermvullend.
    await video.play();

    const decode = await makeDecoder(video);

    if (!decode) return;

    setStatus('');

    let busy = false;

    const tick = async () => {
      if (!busy && video.readyState === 4 && !el('verdict').classList.contains('show')) {
        busy = true;
        try {
          const value = await decode();
          if (value && value === repeat.value && Date.now() < repeat.until) {
            // Nog dezelfde telefoon in beeld: niet opnieuw beoordelen.
            repeat.until = Date.now() + REPEAT_MS;
          } else if (value) {
            repeat.value = value;
            repeat.until = 0;
            await handleScan(value);
          }
        } catch {}
        busy = false;
      }
      requestAnimationFrame(tick);
    };
    requestAnimationFrame(tick);
  }

  // ---- schermen -----------------------------------------------------------
  async function showEvents() {
    el('setup').hidden = true;
    const list = el('eventList');
    list.innerHTML = '';

    try {
      const data = await api('/events');
      if (!data.events.length) {
        const li = document.createElement('li');
        li.className = 'muted';
        li.textContent = T.noEvent;
        list.appendChild(li);
      }
      for (const ev of data.events) {
        const li = listRow(ev.title, ev.start_label, ev.checked_in + '/' + ev.total);
        li.addEventListener('click', () => selectEvent(ev.id, ev.title));
        list.appendChild(li);
      }
      el('picker').hidden = false;
    } catch {
      el('setup').hidden = false;
    }
  }

  async function selectEvent(id, title) {
    state.eventId = id;
    state.lastSync = '';
    state.lastAfterId = 0;
    state.scannedHere = new Set();
    store.set('eventId', id);
    store.set('lastSync', '');
    store.set('lastAfterId', 0);
    store.set('scannedHere', []);
    state.conflicts = [];
    store.set('conflicts', []);
    renderConflicts();

    // Een andere avond is een andere deur, met een eigen hoofdscanner.
    Object.assign(state, {
      role: '', mainSeq: 0, main: null, acknowledged: false, helpers: [], ackPending: [],
      known: new Set(), hbSince: '', takeover: null, actAsHelper: false, ownRisk: false,
    });
    saveDoor();
    store.set('takeover', null);
    store.set('knownHelpers', []);
    store.set('hbSince', '');
    clearTimeout(hbTimer);
    renderRole();

    el('eventName').textContent = title;
    el('picker').hidden = true;
    el('scanner').hidden = false;

    await pull();
    startCamera();
  }

  el('saveToken').addEventListener('click', () => {
    const token = el('tokenInput').value.trim();
    if (!token) return;
    state.token = token;
    store.set('token', token);
    showEvents();
  });

  el('manualBtn').addEventListener('click', () => {
    const code = prompt(T.enterCode);
    if (code) handleScan(normalize(code));
  });

  // ---- aan de deur verkopen ------------------------------------------------
  // Alleen met verbinding: geld aannemen dat pas later ergens terechtkomt is
  // een andere belofte dan een scan die later meekomt.
  let sellQty = 1;
  let sellTypeId = 0;

  function renderSellTypes() {
    const list = el('sellTypes');
    list.innerHTML = '';

    for (const type of state.types || []) {
      const gekozen = Number(type.id) === Number(sellTypeId);
      const li = listRow(type.name, type.price, gekozen ? sellQty + ' x' : '+');

      li.addEventListener('click', () => {
        if (Number(type.id) === Number(sellTypeId)) {
          sellQty = sellQty >= 10 ? 1 : sellQty + 1;
        } else {
          sellTypeId = Number(type.id);
          sellQty = 1;
        }

        renderSellTypes();
      });

      list.appendChild(li);
    }
  }

  async function sell(method) {
    if (!navigator.onLine) {
      el('sellStatus').textContent = T.sellOffline;

      return;
    }

    if (!sellTypeId) {
      el('sellStatus').textContent = T.sellPick;

      return;
    }

    el('sellStatus').textContent = T.sellBusy;

    try {
      const data = await api('/sell', {
        method: 'POST',
        body: JSON.stringify({
          event_id: state.eventId,
          ticket_type_id: sellTypeId,
          qty: sellQty,
          method,
        }),
      });

      state.counts = data.counts;
      updateCount();
      el('sellStatus').textContent = T.sellDone.replace('%1$d', data.admitted).replace('%2$s', data.total);
      showVerdict('ok', '', '');
      sellQty = 1;
      renderSellTypes();
      await pull();
    } catch (error) {
      // Wat de server zegt is bruikbaarder dan "het lukte niet": bij een
      // avond die net vol is staat er precies dat.
      el('sellStatus').textContent = (error.body && error.body.message) || T.sellFailed;
    }
  }

  el('sellBtn').addEventListener('click', () => {
    const panel = el('sellPanel');
    panel.hidden = !panel.hidden;

    if (!panel.hidden) {
      el('sellStatus').textContent = navigator.onLine ? '' : T.sellOffline;
      renderSellTypes();
    }
  });

  el('undoBtn').addEventListener('click', undoLast);
  el('becomeMainBtn').addEventListener('click', becomeMain);
  el('ownRiskBtn').addEventListener('click', chooseOwnRisk);
  el('sellCash').addEventListener('click', () => sell('cash'));
  el('sellCard').addEventListener('click', () => sell('card'));

  el('searchBtn').addEventListener('click', () => {
    const panel = el('searchPanel');
    panel.hidden = !panel.hidden;
    if (!panel.hidden) el('searchInput').focus();
  });

  let searchTimer;
  el('searchInput').addEventListener('input', (e) => {
    clearTimeout(searchTimer);
    const term = e.target.value.trim().toLowerCase();
    searchTimer = setTimeout(async () => {
      const results = el('searchResults');
      results.innerHTML = '';
      if (term.length < 2) return;

      // Eerst lokaal zoeken: dat werkt ook zonder wifi, en dat is precies het
      // moment waarop iemand aan de deur zijn mail niet kan vinden.
      const local = (await getAll('tickets'))
        // Alleen de gasten van vanavond: het toestel bewaart ook de lijsten van
        // eerdere avonden, en aan de deur zoek je niet in vorige week.
        .filter((t) => !t.event_id || String(t.event_id) === String(state.eventId))
        // Het bestelnummer ook zonder hoofdletters: "se-12" vindt "SE-1234".
        .filter((t) => (t.name || '').toLowerCase().includes(term) || String(t.order_number || '').toLowerCase().includes(term))
        .slice(0, 15);

      for (const t of local) {
        const li = listRow(t.name || '?', (t.order_number || '') + (t.seat ? ', ' + t.seat : ''), (T.statusLabels || {})[t.status] || t.status);
        li.addEventListener('click', () => handleScan(t.code));
        results.appendChild(li);
      }
    }, 200);
  });

  el('syncBtn').addEventListener('click', flush);
  el('conflictSeen').addEventListener('click', () => {
    state.conflicts = [];
    store.set('conflicts', []);
    renderConflicts();
  });
  window.addEventListener('online', () => { setNet(); flush(); });
  window.addEventListener('offline', () => { state.reachable = false; renderStatus(); });

  // ---- start --------------------------------------------------------------
  (async () => {
    db = await openDb();
    setNet();

    const params = new URLSearchParams(location.search);
    const fromUrl = params.get('t');
    if (fromUrl) {
      state.token = fromUrl;
      store.set('token', fromUrl);
      history.replaceState({}, '', location.pathname);
    }

    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.register(SW).catch(() => {});
    }

    if (!state.token) return;

    if (state.eventId) {
      el('setup').hidden = true;
      el('scanner').hidden = false;
      const remembered = store.get('eventTitle', '');
      if (remembered) el('eventName').textContent = remembered;
      updateCount();
      renderConflicts();
      renderRole();
      try { await pull(); } catch { state.reachable = false; }
      renderStatus();
      startCamera();
      // Een hoofdscanner meldt zich meteen, ook als hij dat al was.
      scheduleHeartbeat(0);
    } else {
      showEvents();
    }

    setInterval(flush, 30000);
  })();
})();
