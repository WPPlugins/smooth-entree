/*
  Genummerde plaatsen, in het evenementscherm: de rijen in de tabel worden
  hieronder getekend als zaal, zoals de gast hem ziet. Een klik op een stoel
  zet hem op "niet te koop", nog een klik op "rolstoelplek", en nog een klik
  weer terug. Het script schrijft dat in de velden van de rij; opslaan doet
  het formulier zelf, dus zonder script werkt alles ook.

  Verkochte stoelen staan donker en zijn niet aan te klikken: die horen bij
  een gast.
*/
(() => {
  'use strict';

  const root = document.querySelector('[data-smoothentree-seatplan]');

  if (!root || typeof smoothentreeSeatplan === 'undefined') {
    return;
  }

  const t = smoothentreeSeatplan;
  const cfg = JSON.parse(root.getAttribute('data-smoothentree-seatplan') || '{}');
  const taken = new Set(cfg.taken || []);
  const types = cfg.types || {};
  const body = root.querySelector('[data-smoothentree-seatrows]');
  const template = root.querySelector('[data-smoothentree-seatrow-template]');
  const preview = root.querySelector('[data-smoothentree-seatpreview]');
  let counter = 1000;

  const typeIds = Object.keys(types).filter((id) => id !== '0');
  const zoneOf = (typeId) => Math.max(0, typeIds.indexOf(String(typeId))) % 6;

  /** "1, 3-5" wordt [1, 3, 4, 5]. Hetzelfde als SeatPlan::numbers(). */
  const numbers = (text) => {
    const out = new Set();
    String(text || '')
      .split(/[\s,;]+/)
      .forEach((part) => {
        const range = part.match(/^(\d{1,4})\s*-\s*(\d{1,4})$/);
        if (range) {
          let from = Number(range[1]);
          let to = Number(range[2]);
          if (from > to) [from, to] = [to, from];
          if (to - from <= 120) for (let n = from; n <= to; n++) out.add(n);
        } else if (/^\d{1,4}$/.test(part)) {
          out.add(Number(part));
        }
      });
    return [...out].sort((a, b) => a - b);
  };

  /** [1, 2, 3, 7] wordt "1-3, 7". */
  const toText = (list) => {
    const sorted = [...new Set(list)].sort((a, b) => a - b);
    const parts = [];
    let start = null;
    let prev = null;
    sorted.forEach((n) => {
      if (prev !== null && n === prev + 1) {
        prev = n;
        return;
      }
      if (start !== null) parts.push(start === prev ? String(start) : `${start}-${prev}`);
      start = n;
      prev = n;
    });
    if (start !== null) parts.push(start === prev ? String(start) : `${start}-${prev}`);
    return parts.join(', ');
  };

  const field = (tr, name) => tr.querySelector(`[data-f="${name}"]`);

  const readRows = () =>
    [...body.querySelectorAll('[data-smoothentree-seatrow]')]
      .map((tr) => ({
        tr,
        section: field(tr, 'section').value.trim().replace(/\|/g, ' '),
        label: field(tr, 'label').value.trim().replace(/\|/g, ' '),
        seats: Math.min(120, Math.max(0, parseInt(field(tr, 'seats').value, 10) || 0)),
        start: Math.max(0, parseInt(field(tr, 'start').value, 10) || 0),
        reverse: field(tr, 'reverse').checked,
        type: field(tr, 'type').value,
        aisles: numbers(field(tr, 'aisles').value),
        blocked: numbers(field(tr, 'blocked').value),
        wheelchair: numbers(field(tr, 'wheelchair').value),
        remove: field(tr, 'remove').checked,
      }))
      .filter((row) => !row.remove && row.label !== '' && row.seats > 0);

  const el = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  };

  const render = () => {
    const rows = readRows();
    preview.hidden = false;
    preview.textContent = '';

    if (!rows.length) {
      preview.append(el('p', 'description', t.empty));
      return;
    }

    preview.append(el('p', 'description', t.hint));

    const map = el('div', 'smoothentree-seatmap');
    map.append(el('div', 'smoothentree-seatmap__stage', t.stage));

    let section = null;
    let forSale = 0;
    const usedTypes = new Set();

    rows.forEach((row) => {
      if (row.section !== section) {
        section = row.section;
        if (section !== '') map.append(el('div', 'smoothentree-seatmap__section', section));
      }

      const line = el('div', 'smoothentree-seatmap__row');
      line.append(el('span', 'smoothentree-seatmap__label', row.label));

      for (let pos = 0; pos < row.seats; pos++) {
        const n = row.reverse ? row.start + row.seats - 1 - pos : row.start + pos;
        const key = `${row.section}|${row.label}|${n}`;
        const seat = el('button', 'smoothentree-seat', String(n));
        seat.type = 'button';
        seat.style.setProperty('--zone', `var(--smoothentree-zone-${zoneOf(row.type)})`);

        let state = '';
        if (taken.has(key)) state = t.sold;
        else if (row.blocked.includes(n)) state = t.blocked;
        else if (row.wheelchair.includes(n)) state = t.wheelchair;

        if (taken.has(key)) {
          seat.classList.add('is-taken');
          seat.disabled = true;
        } else if (row.blocked.includes(n)) {
          seat.classList.add('is-blocked');
        } else if (row.wheelchair.includes(n)) {
          seat.classList.add('is-wheelchair');
        }

        if (!row.blocked.includes(n)) {
          forSale++;
          usedTypes.add(row.type);
        }
        if (row.type === '0') seat.classList.add('is-untyped');

        const name = `${t.row} ${row.label}, ${n}`;
        seat.title = state ? `${name} (${state})` : `${name}${types[row.type] && row.type !== '0' ? ` (${types[row.type]})` : ''}`;
        seat.setAttribute('aria-label', seat.title);

        seat.addEventListener('click', () => {
          const blocked = numbers(field(row.tr, 'blocked').value).filter((x) => x !== n);
          const wheel = numbers(field(row.tr, 'wheelchair').value).filter((x) => x !== n);
          if (row.blocked.includes(n)) wheel.push(n);
          else if (!row.wheelchair.includes(n)) blocked.push(n);
          field(row.tr, 'blocked').value = toText(blocked);
          field(row.tr, 'wheelchair').value = toText(wheel);
          render();
          const again = preview.querySelector(`[data-key="${CSS.escape(key)}"]`);
          if (again) again.focus();
        });
        seat.dataset.key = key;
        line.append(seat);

        if (row.aisles.includes(n) && pos < row.seats - 1) {
          line.append(el('span', 'smoothentree-seatmap__aisle'));
        }
      }

      line.append(el('span', 'smoothentree-seatmap__label', row.label));
      map.append(line);
    });

    const scroll = el('div', 'smoothentree-seatmap__scroll');
    scroll.append(map);
    preview.append(scroll);

    const legend = el('ul', 'smoothentree-seatmap__legend');
    [...usedTypes]
      .filter((id) => id !== '0' && types[id])
      .forEach((id) => {
        const item = el('li', '', types[id]);
        const dot = el('span', 'smoothentree-seat smoothentree-seat--dot');
        dot.style.setProperty('--zone', `var(--smoothentree-zone-${zoneOf(id)})`);
        item.prepend(dot);
        legend.append(item);
      });
    [
      ['is-wheelchair', t.wheelchair],
      ['is-blocked', t.blocked],
      ['is-taken', t.sold],
    ].forEach(([cls, label]) => {
      const item = el('li', '', label);
      item.prepend(el('span', `smoothentree-seat smoothentree-seat--dot ${cls}`));
      legend.append(item);
    });
    preview.append(legend);
    preview.append(el('p', 'description', t.total.replace('%d', String(forSale))));
  };

  const addRow = (values = {}) => {
    const html = template.innerHTML.replace(/__i__/g, String(counter++));
    const holder = document.createElement('tbody');
    holder.innerHTML = html;
    const tr = holder.firstElementChild;
    Object.entries(values).forEach(([name, value]) => {
      const input = field(tr, name);
      if (input) input.value = value;
    });
    body.append(tr);
    return tr;
  };

  // Een lege regel onderaan is er al voor wie zonder script werkt. Met
  // script komt er een knop voor een nieuwe rij.
  const add = el('button', 'button', t.addRow);
  add.type = 'button';
  add.addEventListener('click', () => {
    const tr = addRow();
    field(tr, 'label').focus();
  });
  root.querySelector('.smoothentree-seatplan__scroll').after(add);

  // Snel een hele zaal.
  const gen = root.querySelector('[data-smoothentree-seatgen]');
  if (gen) {
    gen.addEventListener('click', () => {
      const box = gen.closest('fieldset');
      const value = (name) => box.querySelector(`[name="smoothentree_seatgen[${name}]"]`);
      const from = value('from').value.trim().toUpperCase();
      const to = value('to').value.trim().toUpperCase();
      const seats = parseInt(value('seats').value, 10) || 0;
      let labels = [];

      if (/^\d+$/.test(from) && /^\d+$/.test(to)) {
        const a = Number(from);
        const b = Number(to);
        for (let n = Math.min(a, b); n <= Math.max(a, b); n++) labels.push(String(n));
      } else if (/^[A-Z]$/.test(from) && /^[A-Z]$/.test(to)) {
        const a = from.charCodeAt(0);
        const b = to.charCodeAt(0);
        for (let c = Math.min(a, b); c <= Math.max(a, b); c++) labels.push(String.fromCharCode(c));
      }

      if (!labels.length || seats <= 0) {
        value(labels.length ? 'seats' : 'from').focus();
        return;
      }

      labels = labels.slice(0, 100);

      // Lege regels eerst opruimen, anders staat de nieuwe zaal onder een gat.
      body.querySelectorAll('[data-smoothentree-seatrow]').forEach((tr) => {
        if (field(tr, 'label').value.trim() === '' && field(tr, 'seats').value === '') tr.remove();
      });

      labels.forEach((label) =>
        addRow({ section: value('section').value, label, seats: String(seats), start: '1', type: value('type').value }),
      );

      // Leeg, zodat de server ze bij het opslaan niet nog een keer toevoegt.
      ['from', 'to', 'seats', 'section'].forEach((name) => {
        value(name).value = '';
      });
      render();
    });
  }

  body.addEventListener('input', render);
  body.addEventListener('change', render);

  render();
})();
