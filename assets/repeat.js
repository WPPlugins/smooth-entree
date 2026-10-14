/*
  Herhalen, in het evenementscherm: een regel kiezen en op een kalender zien
  welke avonden er komen. Klik een datum aan om hem toe te voegen, of klik een
  voorgestelde datum weg om hem over te slaan.

  Het script rekent alleen met datums (jjjj-mm-dd). De kloktijd komt van het
  evenement zelf en zet de server erbij, zodat de zomer- en wintertijd goed
  blijft gaan. Wat de server krijgt:

    smoothentree_series_dates   de datums die er bij het opslaan bij komen
    smoothentree_series_skip    voorgestelde datums die weggeklikt zijn
    smoothentree_series_js      1: de datums hierboven gelden, niet uitrekenen
*/
(() => {
  'use strict';

  const root = document.querySelector('[data-smoothentree-repeat]');
  const select = document.querySelector('[data-smoothentree-repeat-rule]');

  if (!root || !select || typeof smoothentreeRepeat === 'undefined') {
    return;
  }

  const t = smoothentreeRepeat;
  const cfg = JSON.parse(root.getAttribute('data-smoothentree-repeat') || '{}');
  const form = root.closest('form') || document;
  const field = (name) => form.querySelector(`[name="${name}"]`) || document.querySelector(`[name="${name}"]`);
  const startInput = field('_smoothentree_start');
  const datesInput = field('smoothentree_series_dates');
  const skipInput = field('smoothentree_series_skip');
  const jsInput = field('smoothentree_series_js');

  const existing = new Set(cfg.existing || []);
  const skip = new Set(cfg.skip || []);
  const extra = new Set();
  const locale = t.locale || document.documentElement.lang || 'en';

  // Datums als tekst jjjj-mm-dd, rekenen in UTC zodat er nooit een uur
  // tussen komt.
  const parse = (s) => {
    const [y, m, d] = s.split('-').map(Number);
    return new Date(Date.UTC(y, m - 1, d));
  };
  const iso = (date) => date.toISOString().slice(0, 10);
  const addDays = (s, n) => {
    const d = parse(s);
    d.setUTCDate(d.getUTCDate() + n);
    return iso(d);
  };
  const weekdayOf = (s) => ((parse(s).getUTCDay() + 6) % 7) + 1; // 1 = maandag
  const daysIn = (y, m) => new Date(Date.UTC(y, m, 0)).getUTCDate();

  const today = cfg.today;
  const last = (() => {
    const d = parse(today);
    d.setUTCMonth(d.getUTCMonth() + (cfg.pickMonths || 12));
    return iso(d);
  })();

  const start = () => (startInput && startInput.value ? startInput.value.slice(0, 10) : '');

  /** De datums die de regel voorstelt, na de aanvang, een kwartaal vooruit. */
  const pattern = () => {
    const rule = select.value;
    const s = start();
    const out = [];

    if (!s || !rule || 'manual' === rule) {
      return out;
    }

    const until = addDays(today, 7 * (cfg.horizonWeeks || 12));

    if ('weekly' === rule || 'biweekly' === rule) {
      const step = 'weekly' === rule ? 7 : 14;
      for (let d = addDays(s, step); d <= until; d = addDays(d, step)) {
        out.push(d);
      }
      return out;
    }

    const which = rule.replace('monthly-', '');
    const weekday = weekdayOf(s);
    let [y, m] = s.split('-').map(Number);

    for (let i = 0; i < 36; i++) {
      m += 1;
      if (m > 12) {
        m = 1;
        y += 1;
      }

      const firstWeekday = weekdayOf(`${y}-${String(m).padStart(2, '0')}-01`);
      let day = 1 + ((weekday - firstWeekday + 7) % 7);

      if ('last' === which) {
        while (day + 7 <= daysIn(y, m)) day += 7;
      } else {
        day += 7 * (Number(which) - 1);
      }

      const d = `${y}-${String(m).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
      if (d > until) break;
      out.push(d);
    }

    return out;
  };

  /** Wat er bij het opslaan bij komt. */
  const added = () => {
    const set = new Set();
    const open = (d) => d >= today && d <= last && !existing.has(d) && d !== start();

    pattern().forEach((d) => {
      if (!skip.has(d) && open(d)) set.add(d);
    });
    extra.forEach((d) => {
      if (open(d)) set.add(d);
    });

    return [...set].sort();
  };

  // De maand waarmee de kalender begint, en welke maand je bekijkt.
  let offset = 0;
  const firstMonth = () => {
    const s = start() || today;
    const base = s < today ? today : s;
    return { y: Number(base.slice(0, 4)), m: Number(base.slice(5, 7)) };
  };

  const monthName = new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' });
  const dayName = new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' });
  const longWeekday = new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' });
  const fullDate = new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });

  /** De maandregels noemen de weekdag van de aanvang. */
  const relabel = () => {
    const s = start();
    if (!s) return;
    const weekday = longWeekday.format(parse(s));
    [...select.options].forEach((option) => {
      if (t.monthly[option.value]) {
        option.textContent = t.monthly[option.value].replace('%s', weekday);
      }
    });
  };

  const render = () => {
    const rule = select.value;
    root.hidden = '' === rule;

    if (jsInput) jsInput.value = '1';
    if (skipInput) skipInput.value = [...skip].sort().join(',');

    const nieuw = added();
    if (datesInput) datesInput.value = '' === rule ? '' : nieuw.join(',');

    if (root.hidden) {
      root.replaceChildren();
      return;
    }

    const proposed = new Set(pattern());
    const s = start();
    const { y: y0, m: m0 } = firstMonth();
    const weekStart = Number(cfg.weekStart ?? 1); // 0 = zondag

    const wrap = document.createElement('div');
    wrap.className = 'smoothentree-repeat__months';

    for (let i = 0; i < 3; i++) {
      let y = y0;
      let m = m0 + offset + i;
      while (m > 12) { m -= 12; y += 1; }
      while (m < 1) { m += 12; y -= 1; }

      const month = document.createElement('div');
      month.className = 'smoothentree-repeat__month';

      const head = document.createElement('div');
      head.className = 'smoothentree-repeat__title';
      head.textContent = monthName.format(new Date(Date.UTC(y, m - 1, 1)));
      month.appendChild(head);

      const grid = document.createElement('div');
      grid.className = 'smoothentree-repeat__grid';

      for (let k = 0; k < 7; k++) {
        const name = document.createElement('span');
        name.className = 'smoothentree-repeat__dayname';
        // 4 januari 1970 was een zondag.
        name.textContent = dayName.format(new Date(Date.UTC(1970, 0, 4 + ((weekStart + k) % 7))));
        grid.appendChild(name);
      }

      const firstDow = parse(`${y}-${String(m).padStart(2, '0')}-01`).getUTCDay();
      const blanks = (firstDow - weekStart + 7) % 7;
      for (let k = 0; k < blanks; k++) {
        grid.appendChild(document.createElement('span'));
      }

      for (let day = 1; day <= daysIn(y, m); day++) {
        const d = `${y}-${String(m).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
        const cell = document.createElement('button');
        cell.type = 'button';
        cell.textContent = String(day);
        cell.dataset.date = d;
        cell.className = 'smoothentree-repeat__day';

        let state = '';
        if (d === s) state = 'is-start';
        else if (existing.has(d)) state = 'is-existing';
        else if (d < today || d > last) state = 'is-off';
        else if (nieuw.includes(d)) state = 'is-new';
        else if (proposed.has(d) && skip.has(d)) state = 'is-skipped';

        if (state) cell.classList.add(state);
        cell.disabled = ['is-start', 'is-existing', 'is-off'].includes(state);
        cell.title = fullDate.format(parse(d)) + ({
          'is-start': ` (${t.thisEvent})`,
          'is-existing': ` (${t.existing})`,
          'is-new': ` (${t.added})`,
          'is-skipped': ` (${t.skipped})`,
        }[state] || '');
        cell.setAttribute('aria-pressed', 'is-new' === state ? 'true' : 'false');

        grid.appendChild(cell);
      }

      month.appendChild(grid);
      wrap.appendChild(month);
    }

    const nav = document.createElement('div');
    nav.className = 'smoothentree-repeat__nav';
    const earlier = document.createElement('button');
    earlier.type = 'button';
    earlier.className = 'button-link';
    earlier.dataset.move = '-3';
    earlier.textContent = `← ${t.earlier}`;
    earlier.disabled = offset <= 0;
    const later = document.createElement('button');
    later.type = 'button';
    later.className = 'button-link';
    later.dataset.move = '3';
    later.textContent = `${t.later} →`;
    later.disabled = offset >= (cfg.pickMonths || 12) - 2;
    nav.append(earlier, later);

    const legend = document.createElement('p');
    legend.className = 'smoothentree-repeat__legend';
    [['is-start', t.thisEvent], ['is-existing', t.existing], ['is-new', t.added], ['is-skipped', t.skipped]].forEach(([cls, label]) => {
      const item = document.createElement('span');
      const swatch = document.createElement('i');
      swatch.className = `smoothentree-repeat__swatch ${cls}`;
      item.append(swatch, label);
      legend.appendChild(item);
    });

    const summary = document.createElement('p');
    summary.className = 'smoothentree-repeat__summary';
    summary.setAttribute('aria-live', 'polite');
    summary.textContent = 0 === nieuw.length ? t.none : t.count.replace('%d', String(nieuw.length));

    root.replaceChildren(nav, wrap, legend, summary);
  };

  root.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) return;

    const move = target.closest('[data-move]');
    if (move) {
      offset = Math.max(0, offset + Number(move.dataset.move));
      render();
      return;
    }

    const cell = target.closest('[data-date]');
    if (!cell || cell.disabled) return;

    const d = cell.dataset.date;
    if (pattern().includes(d)) {
      if (skip.has(d)) skip.delete(d);
      else skip.add(d);
    } else if (extra.has(d)) {
      extra.delete(d);
    } else {
      extra.add(d);
    }

    render();
  });

  select.addEventListener('change', () => {
    offset = 0;
    render();
  });

  if (startInput) {
    startInput.addEventListener('change', () => {
      relabel();
      render();
    });
  }

  relabel();
  render();
})();
