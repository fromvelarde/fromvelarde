/* Radar de Convocatorias · interfaz (sin dependencias) */
(() => {
  'use strict';

  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const csrf = () => (document.querySelector('meta[name="csrf"]') || {}).content || '';
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  function toast(msg) {
    const t = document.createElement('div');
    t.className = 'toast';
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(() => t.remove(), 2500);
  }

  async function api(datos) {
    const r = await fetch('api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf(), Accept: 'application/json' },
      body: JSON.stringify(datos),
      credentials: 'same-origin',
    });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.error || 'Error ' + r.status);
    return j;
  }

  /* ---------- tema claro/oscuro ---------- */
  const btnTema = $('#tema');
  if (btnTema) {
    btnTema.addEventListener('click', () => {
      const raiz = document.documentElement;
      const oscuroAhora = raiz.dataset.tema
        ? raiz.dataset.tema === 'oscuro'
        : matchMedia('(prefers-color-scheme: dark)').matches;
      raiz.dataset.tema = oscuroAhora ? 'claro' : 'oscuro';
      localStorage.setItem('radar-tema', raiz.dataset.tema);
    });
  }

  /* ---------- service worker (PWA) ---------- */
  if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost')) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
  }

  /* ---------- utilidades generales ---------- */
  $$('form[data-confirmar]').forEach((f) => f.addEventListener('submit', (e) => {
    if (!confirm(f.dataset.confirmar)) e.preventDefault();
  }));
  $$('[data-seleccionar]').forEach((el) => el.addEventListener('focus', () => el.select()));

  async function cambiarEstado(ids, estado) {
    await api({ accion: 'estado', ids, estado });
  }
  $$('[data-cambiar-estado]').forEach((b) => b.addEventListener('click', async () => {
    b.disabled = true;
    try { await cambiarEstado([+b.dataset.cambiarEstado], b.dataset.estado); location.reload(); }
    catch (e) { toast(e.message); b.disabled = false; }
  }));
  $$('[data-todas-se-me-paso]').forEach((b) => b.addEventListener('click', async () => {
    b.disabled = true;
    try { await cambiarEstado(b.dataset.todasSeMePaso.split(',').map(Number), 'se_me_paso'); location.reload(); }
    catch (e) { toast(e.message); b.disabled = false; }
  }));

  /* ---------- agregar: envío automático y spinner ---------- */
  const fAnalizar = $('#form-analizar');
  if (fAnalizar) {
    fAnalizar.addEventListener('submit', () => {
      $('#btn-analizar').disabled = true;
      $('.cargando', fAnalizar).hidden = false;
    });
    if (fAnalizar.dataset.autoEnviar) {
      $('#btn-analizar').disabled = true;
      $('.cargando', fAnalizar).hidden = false;
      fAnalizar.submit();
    }
  }

  /* ---------- formulario: recalcular semáforo al cambiar la fecha ---------- */
  const fechaInput = $('input[name="fecha_local"]');
  if (fechaInput) {
    const zonaSel = $('select[name="zona"]');
    const pildora = $('[data-pildora-fecha]');
    const fs = fechaInput.closest('fieldset');
    const actualizar = async () => {
      try {
        const r = await api({ accion: 'previsualizar_fecha', fecha: fechaInput.value, zona: zonaSel.value });
        pildora.className = 'pildora c-' + r.color;
        pildora.textContent = r.texto;
        fs.className = fs.className.replace(/c-borde-\w+/, 'c-borde-' + r.color);
      } catch (e) { /* sin conexión: no pasa nada */ }
    };
    fechaInput.addEventListener('change', actualizar);
    zonaSel.addEventListener('change', actualizar);
  }

  /* ---------- detalle: estado, checklist, notas ---------- */
  const detalle = $('.detalle[data-id]');
  if (detalle) {
    const id = +detalle.dataset.id;
    const sel = $('[data-estado-select]', detalle);
    sel?.addEventListener('change', async () => {
      try { await cambiarEstado([id], sel.value); location.reload(); } catch (e) { toast(e.message); }
    });
    $$('.checklist', detalle).forEach((sec) => {
      $$('input[data-check]', sec).forEach((cb) => cb.addEventListener('change', async () => {
        try {
          const r = await api({ accion: 'check', id, lista: sec.dataset.lista, indice: +cb.dataset.check, hecho: cb.checked });
          $('.progreso', sec).textContent = r.hechos + '/' + r.total;
        } catch (e) { cb.checked = !cb.checked; toast(e.message); }
      }));
    });
    const notas = $('#notas');
    const estadoNotas = $('#notas-estado');
    let temporizador;
    notas?.addEventListener('input', () => {
      estadoNotas.textContent = 'Guardando…';
      clearTimeout(temporizador);
      temporizador = setTimeout(async () => {
        try { await api({ accion: 'notas', id, notas: notas.value }); estadoNotas.textContent = 'Guardado ✓'; }
        catch (e) { estadoNotas.textContent = 'No se pudo guardar: ' + e.message; }
      }, 700);
    });
  }

  /* ================= VISTAS DEL PANEL ================= */
  const datosEl = $('#datos-convocatorias');
  if (!datosEl) return;
  const convs = JSON.parse(datosEl.textContent);
  const ESTADOS = JSON.parse($('#datos-estados').textContent);
  const COLORES = { verde: 'Verde', amarillo: 'Amarillo', rojo: 'Rojo', negro: 'Cerrada', gris: 'Sin fecha' };
  const ORDEN_COLOR = { rojo: 0, amarillo: 1, verde: 2, gris: 3, negro: 4 };

  const mini = (c, cls = '') => {
    if (c.imagen) return `<img class="${cls}" src="${esc(c.imagen)}" alt="" loading="lazy">`;
    let h = 0; for (const ch of c.titulo) h = (h * 31 + ch.codePointAt(0)) % 360;
    return `<span class="${cls} placeholder" style="--tono:${h}">${esc((c.titulo.match(/[\p{L}\p{N}]/u) || ['?'])[0].toUpperCase())}</span>`;
  };
  const iconoEstado = (c) => ESTADOS[c.estado] ? ESTADOS[c.estado].icono : '';
  const horaDe = (c) => c.ts ? new Date(c.ts * 1000).toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' }) : '';

  /* ---- pestañas ---- */
  const pestanas = $$('.pestanas [data-vista]');
  function mostrarVista(v) {
    pestanas.forEach((b) => b.setAttribute('aria-selected', b.dataset.vista === v ? 'true' : 'false'));
    $$('.vista').forEach((el) => { el.hidden = el.id !== 'vista-' + v; });
    localStorage.setItem('radar-vista', v);
    ({ calendario: pintarCalendario, kanban: pintarKanban, lista: pintarLista })[v]();
  }
  pestanas.forEach((b) => b.addEventListener('click', () => mostrarVista(b.dataset.vista)));

  /* ---- calendario ---- */
  const cal = { modo: localStorage.getItem('radar-cal-modo') || 'mes', ref: new Date() };
  const DSEM = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
  const clave = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const lunesDe = (d) => { const x = new Date(d); x.setHours(0, 0, 0, 0); x.setDate(x.getDate() - ((x.getDay() + 6) % 7)); return x; };

  function pintarCalendario() {
    const cont = $('#vista-calendario');
    const porDia = {};
    convs.forEach((c) => { if (c.fecha_dia) (porDia[c.fecha_dia] ||= []).push(c); });
    Object.values(porDia).forEach((l) => l.sort((a, b) => a.ts - b.ts));

    let inicio, dias, titulo;
    if (cal.modo === 'mes') {
      const primero = new Date(cal.ref.getFullYear(), cal.ref.getMonth(), 1);
      inicio = lunesDe(primero);
      const ultimo = new Date(cal.ref.getFullYear(), cal.ref.getMonth() + 1, 0);
      const fin = lunesDe(ultimo); fin.setDate(fin.getDate() + 6);
      dias = Math.round((fin - inicio) / 864e5) + 1;
      titulo = primero.toLocaleDateString('es-ES', { month: 'long', year: 'numeric' });
      titulo = titulo.charAt(0).toUpperCase() + titulo.slice(1);
    } else {
      inicio = lunesDe(cal.ref);
      dias = 7;
      const fin = new Date(inicio); fin.setDate(fin.getDate() + 6);
      titulo = `${inicio.toLocaleDateString('es-ES', { day: 'numeric', month: 'short' })} – ${fin.toLocaleDateString('es-ES', { day: 'numeric', month: 'short', year: 'numeric' })}`;
    }
    const hoy = clave(new Date());
    let html = `<div class="cal-barra">
      <button class="btn" data-cal="prev" aria-label="Anterior">‹</button>
      <button class="btn" data-cal="hoy">Hoy</button>
      <button class="btn" data-cal="next" aria-label="Siguiente">›</button>
      <h3>${esc(titulo)}</h3><span class="espacio"></span>
      <div class="segmentado"><button data-modo="mes" class="${cal.modo === 'mes' ? 'activo' : ''}">Mes</button><button data-modo="semana" class="${cal.modo === 'semana' ? 'activo' : ''}">Semana</button></div>
    </div><div class="cal ${cal.modo}">`;
    html += DSEM.map((d) => `<div class="cal-dsem">${d}</div>`).join('');
    for (let i = 0; i < dias; i++) {
      const d = new Date(inicio); d.setDate(d.getDate() + i);
      const k = clave(d);
      const fuera = cal.modo === 'mes' && d.getMonth() !== cal.ref.getMonth();
      const etiqueta = cal.modo === 'semana' ? `${DSEM[i]} ${d.getDate()}` : d.getDate();
      html += `<div class="cal-dia ${fuera ? 'fuera' : ''} ${k === hoy ? 'hoy' : ''}"><span class="cal-num" style="${cal.modo === 'semana' ? 'width:auto;padding:0 .5rem;border-radius:999px' : ''}">${etiqueta}</span>`;
      (porDia[k] || []).forEach((c) => {
        html += `<a class="cal-ev c-${c.color} ${c.atenuada ? 'atenuada' : ''}" href="convocatoria.php?id=${c.id}" title="${esc(c.titulo)} · ${esc(c.cuenta_atras)}">
          ${mini(c)}<span class="t">${c.atenuada ? iconoEstado(c) + ' ' : ''}${esc(c.titulo)}</span>${cal.modo === 'semana' ? `<span class="h">${horaDe(c)} · ${esc(c.cuenta_atras)}</span>` : ''}</a>`;
      });
      html += '</div>';
    }
    html += '</div>';
    const sinFecha = convs.filter((c) => !c.fecha_dia);
    if (sinFecha.length) {
      html += `<p class="ayuda">Sin fecha límite: ${sinFecha.map((c) => `<a href="convocatoria.php?id=${c.id}">${esc(c.titulo)}</a>`).join(', ')}</p>`;
    }
    cont.innerHTML = html;
    $$('[data-cal]', cont).forEach((b) => b.addEventListener('click', () => {
      const paso = b.dataset.cal === 'prev' ? -1 : 1;
      if (b.dataset.cal === 'hoy') cal.ref = new Date();
      else if (cal.modo === 'mes') cal.ref = new Date(cal.ref.getFullYear(), cal.ref.getMonth() + paso, 1);
      else { cal.ref = new Date(cal.ref); cal.ref.setDate(cal.ref.getDate() + 7 * paso); }
      pintarCalendario();
    }));
    $$('[data-modo]', cont).forEach((b) => b.addEventListener('click', () => {
      cal.modo = b.dataset.modo; localStorage.setItem('radar-cal-modo', cal.modo); pintarCalendario();
    }));
  }

  /* ---- kanban ---- */
  function tarjeta(c) {
    const [hechos, total] = c.progreso;
    const opciones = Object.entries(ESTADOS).map(([k, e]) => `<option value="${k}" ${k === c.estado ? 'selected' : ''}>${e.icono} ${esc(e.nombre)}</option>`).join('');
    return `<div class="tarjeta c-${c.color} ${c.atenuada ? 'atenuada' : ''}" draggable="true" data-id="${c.id}">
      ${c.atenuada ? `<span class="icono-estado" title="${esc(ESTADOS[c.estado].nombre)}">${iconoEstado(c)}</span>` : ''}
      <div class="cab">${mini(c, "mini").replace("<img ", "<img draggable=\"false\" ")}<a class="tit" draggable="false" href="convocatoria.php?id=${c.id}">${esc(c.titulo)}</a></div>
      <div class="meta"><span>${esc(c.organizacion)}</span><span class="pildora c-${c.color}">${esc(c.cuenta_atras)}</span></div>
      ${c.sugerir ? '<div class="aviso-pasada">⌛ Cerró: ¿se te pasó?</div>' : ''}
      ${total ? `<div class="barra-prog" title="Checklist ${hechos}/${total}"><i style="width:${Math.round(hechos / total * 100)}%"></i></div>` : ''}
      <select aria-label="Cambiar estado" data-sel-estado>${opciones}</select>
    </div>`;
  }

  async function moverA(id, estado) {
    const c = convs.find((x) => x.id === id);
    if (!c || c.estado === estado) return;
    const previo = c.estado;
    c.estado = estado;
    c.atenuada = ['enviada', 'descartada'].includes(estado);
    c.sugerir = c.color === 'negro' && ['por_revisar', 'en_proceso'].includes(estado);
    pintarKanban();
    try { await cambiarEstado([id], estado); toast('Movida a «' + ESTADOS[estado].nombre + '»'); }
    catch (e) { c.estado = previo; pintarKanban(); toast(e.message); }
  }

  function pintarKanban() {
    const cont = $('#vista-kanban');
    let html = '<div class="kanban">';
    for (const [k, e] of Object.entries(ESTADOS)) {
      const lista = convs.filter((c) => c.estado === k).sort((a, b) => (a.ts ?? 9e12) - (b.ts ?? 9e12));
      html += `<div class="columna" data-estado="${k}"><h3>${e.icono} ${esc(e.nombre)} <small>${lista.length}</small></h3>${lista.map(tarjeta).join('')}</div>`;
    }
    cont.innerHTML = html + '</div>';

    $$('.tarjeta', cont).forEach((t) => {
      t.addEventListener('dragstart', (ev) => { ev.dataTransfer.setData('text/plain', t.dataset.id); ev.dataTransfer.effectAllowed = 'move'; t.classList.add('arrastrando'); });
      t.addEventListener('dragend', () => t.classList.remove('arrastrando'));
      $('[data-sel-estado]', t).addEventListener('change', (ev) => moverA(+t.dataset.id, ev.target.value));
    });
    $$('.columna', cont).forEach((col) => {
      col.addEventListener('dragover', (ev) => { ev.preventDefault(); col.classList.add('sobre'); });
      col.addEventListener('dragleave', () => col.classList.remove('sobre'));
      col.addEventListener('drop', (ev) => {
        ev.preventDefault(); col.classList.remove('sobre');
        moverA(+ev.dataTransfer.getData('text/plain'), col.dataset.estado);
      });
    });
  }

  /* ---- lista / tabla ---- */
  const lista = { orden: 'ts', dir: 1, color: '', estado: '', org: '', ambito: '', q: '' };
  function opcionesUnicas(campo) {
    return [...new Set(convs.map((c) => c[campo]).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'es'));
  }
  function pintarLista() {
    const cont = $('#vista-lista');
    if (!cont.dataset.iniciada) {
      cont.dataset.iniciada = '1';
      cont.innerHTML = `<div class="filtros">
        <input type="search" data-f="q" placeholder="Buscar…" aria-label="Buscar">
        <select data-f="color" aria-label="Color"><option value="">Todos los colores</option>${Object.entries(COLORES).map(([k, v]) => `<option value="${k}">${v}</option>`).join('')}</select>
        <select data-f="estado" aria-label="Estado"><option value="">Todos los estados</option>${Object.entries(ESTADOS).map(([k, e]) => `<option value="${k}">${e.icono} ${esc(e.nombre)}</option>`).join('')}</select>
        <select data-f="org" aria-label="Organización"><option value="">Todas las organizaciones</option>${opcionesUnicas('organizacion').map((o) => `<option>${esc(o)}</option>`).join('')}</select>
        <select data-f="ambito" aria-label="Ámbito"><option value="">Todos los ámbitos</option>${opcionesUnicas('ambito').map((o) => `<option>${esc(o)}</option>`).join('')}</select>
      </div>
      <div class="tabla-envoltura"><table class="tabla"><thead><tr>
        <th data-orden="color">Color</th><th data-orden="titulo">Convocatoria</th><th data-orden="organizacion">Organización</th>
        <th data-orden="ts">Fecha límite</th><th data-orden="estado">Estado</th><th data-orden="ambito">Ámbito</th><th data-orden="monto">Monto</th>
      </tr></thead><tbody></tbody></table></div><p class="ayuda" data-total></p>`;
      $$('[data-f]', cont).forEach((el) => el.addEventListener('input', () => { lista[el.dataset.f] = el.value; pintarFilas(); }));
      $$('th[data-orden]', cont).forEach((th) => th.addEventListener('click', () => {
        const k = th.dataset.orden;
        lista.dir = lista.orden === k ? -lista.dir : 1; lista.orden = k; pintarFilas();
      }));
    }
    $$('[data-f]', cont).forEach((el) => { el.value = lista[el.dataset.f]; });
    pintarFilas();
  }
  function pintarFilas() {
    const cont = $('#vista-lista');
    const q = lista.q.trim().toLowerCase();
    const filas = convs.filter((c) =>
      (!lista.color || c.color === lista.color) && (!lista.estado || c.estado === lista.estado) &&
      (!lista.org || c.organizacion === lista.org) && (!lista.ambito || c.ambito === lista.ambito) &&
      (!q || (c.titulo + ' ' + c.organizacion + ' ' + c.ambito + ' ' + c.monto).toLowerCase().includes(q)));
    const k = lista.orden;
    const val = (c) => k === 'color' ? ORDEN_COLOR[c.color] : k === 'ts' ? (c.ts ?? 9e12) : k === 'estado' ? Object.keys(ESTADOS).indexOf(c.estado) : String(c[k] || '').toLowerCase();
    filas.sort((a, b) => { const x = val(a), y = val(b); return (x > y ? 1 : x < y ? -1 : 0) * lista.dir; });
    $('tbody', cont).innerHTML = filas.map((c) => `<tr class="${c.atenuada ? 'atenuada' : ''}">
      <td class="col-color c-${c.color}" title="${COLORES[c.color]}"><span class="punto"></span></td>
      <td><a href="convocatoria.php?id=${c.id}">${esc(c.titulo)}</a></td>
      <td>${esc(c.organizacion)}</td>
      <td><span class="pildora c-${c.color}">${esc(c.cuenta_atras)}</span><br><small>${esc(c.fecha_legible)}</small></td>
      <td>${iconoEstado(c)} ${esc(ESTADOS[c.estado]?.nombre || c.estado)}${c.sugerir ? ' <span class="aviso-pasada">¿se te pasó?</span>' : ''}</td>
      <td>${esc(c.ambito)}</td><td>${esc(c.monto)}</td></tr>`).join('') || '<tr><td colspan="7" class="vacio">No hay convocatorias con esos filtros.</td></tr>';
    $$('th[data-orden]', cont).forEach((th) => { th.classList.toggle('asc', th.dataset.orden === k && lista.dir === 1); th.classList.toggle('desc', th.dataset.orden === k && lista.dir === -1); });
    $('[data-total]', cont).textContent = `${filas.length} de ${convs.length} convocatorias`;
  }

  // Las tarjetas del resumen abren la lista filtrada por color.
  $$('[data-filtro-color]').forEach((b) => b.addEventListener('click', () => {
    lista.color = b.dataset.filtroColor; lista.estado = '';
    mostrarVista('lista');
    $('#vista-lista').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }));

  mostrarVista(localStorage.getItem('radar-vista') || 'calendario');
})();
