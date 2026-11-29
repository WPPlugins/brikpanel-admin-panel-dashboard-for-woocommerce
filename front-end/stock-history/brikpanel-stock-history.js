/**
 * BrikPanel - stock history: the Products > Stock history page and the
 * product editor's history window (front-end/stock-history/).
 *
 * Rows arrive formatted by the server (dates, numbers, names, links); this
 * script only places text, never markup from the server. Every word comes
 * from brikpanelStockHistory.i18n.
 */
(function () {
	'use strict';

	var cfg = window.brikpanelStockHistory || {};
	var t = cfg.i18n || {};

	function el(tag, attrs, text) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (key) {
				if (key === 'className') {
					node.className = attrs[key];
				} else {
					node.setAttribute(key, attrs[key]);
				}
			});
		}
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	function request(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', cfg.nonce || '');
		Object.keys(data || {}).forEach(function (key) {
			if (data[key] !== undefined && data[key] !== null && data[key] !== '') {
				body.append(key, String(data[key]));
			}
		});
		return fetch(cfg.ajax_url, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (res) { return res.json(); })
			.then(function (json) {
				if (!json || !json.success) {
					// The callers show t.error; the answer travels for debugging.
					return Promise.reject(json || {});
				}
				return json.data || {};
			});
	}

	// "12 → 9" with the change as its own badge.
	function changeNode(row) {
		var box = el('span', { className: 'brikpanel-sh-change' });
		box.appendChild(el('span', { className: 'brikpanel-sh-qty' }, row.old));
		box.appendChild(el('span', { className: 'brikpanel-sh-arrow', 'aria-hidden': 'true' }, '→')); // i18n-ignore: arrow sign, not text.
		box.appendChild(el('span', { className: 'brikpanel-sh-qty brikpanel-sh-qty--new' }, row.new));
		if (row.delta) {
			box.appendChild(el('span', { className: 'brikpanel-sh-delta is-' + (row.direction || 'down') }, row.delta));
		}
		return box;
	}

	function reasonNode(row) {
		var box = el('span', { className: 'brikpanel-sh-reason' });
		box.appendChild(el('span', null, row.reason));
		if (row.ref_label) {
			if (row.ref_url) {
				box.appendChild(el('a', { href: row.ref_url, className: 'brikpanel-sh-ref' }, row.ref_label));
			} else {
				box.appendChild(el('span', { className: 'brikpanel-sh-ref' }, row.ref_label));
			}
		}
		return box;
	}

	// =========================================================================
	// The page
	// =========================================================================

	function initPage() {
		var root = document.getElementById('brikpanel-stock-history');
		if (!root) {
			return;
		}
		var table = document.getElementById('brikpanel-sh-table');
		var tbody = document.getElementById('brikpanel-sh-tbody');
		var pager = document.getElementById('brikpanel-sh-pager');
		var newerBtn = document.getElementById('brikpanel-sh-newer');
		var olderBtn = document.getElementById('brikpanel-sh-older');
		var person = document.getElementById('brikpanel-sh-person');
		var source = document.getElementById('brikpanel-sh-source');
		var from = document.getElementById('brikpanel-sh-from');
		var to = document.getElementById('brikpanel-sh-to');
		var search = document.getElementById('brikpanel-sh-product');
		var list = document.getElementById('brikpanel-sh-product-list');
		var fit = (table && window.brikpanelFitTable) ? window.brikpanelFitTable(table, { labels: 'head', slack: 0 }) : null;

		(cfg.people || []).forEach(function (p) {
			person.appendChild(el('option', { value: String(p.value) }, p.label));
		});
		(cfg.sources || []).forEach(function (s) {
			source.appendChild(el('option', { value: String(s.value) }, s.label));
		});

		// The products list and the editor link here with ?product=ID.
		var linked = parseInt(new URLSearchParams(window.location.search).get('product'), 10) || 0;
		var state = {
			product: linked > 0 ? linked : 0,
			first: 0,
			last: 0,
			busy: false
		};

		var picked = '';

		function filtered() {
			return state.product || person.value !== '-1' || source.value !== '-1' || from.value || to.value;
		}

		function message(text) {
			tbody.textContent = '';
			var tr = el('tr', { className: 'brikpanel-sh-message' });
			var td = el('td', { colspan: '5' }, text);
			tr.appendChild(td);
			tbody.appendChild(tr);
			pager.hidden = true;
			if (fit) fit.refit();
		}

		function render(data) {
			var rows = data.rows || [];
			if (!rows.length) {
				message(filtered() ? t.empty_filter : t.empty);
				return;
			}
			tbody.textContent = '';
			rows.forEach(function (row) {
				var tr = el('tr', { 'data-id': String(row.id) });
				if (row.note) {
					tr.className = 'brikpanel-sh-note-row';
					var noteTd = el('td', { colspan: '5' });
					noteTd.appendChild(el('span', { className: 'brikpanel-sh-date' }, row.date));
					noteTd.appendChild(el('span', { className: 'brikpanel-sh-note-text' }, row.reason));
					tr.appendChild(noteTd);
					tbody.appendChild(tr);
					return;
				}
				tr.appendChild(el('td', { className: 'brikpanel-sh-date' }, row.date));
				var productTd = el('td', { className: 'brikpanel-fit-lead brikpanel-sh-product' });
				if (row.product_url) {
					productTd.appendChild(el('a', { href: row.product_url }, row.product));
				} else {
					productTd.textContent = row.product;
				}
				tr.appendChild(productTd);
				var changeTd = el('td', { className: 'brikpanel-sh-num brikpanel-fit-headline' });
				changeTd.appendChild(changeNode(row));
				tr.appendChild(changeTd);
				tr.appendChild(el('td', { className: 'brikpanel-sh-who' }, row.who));
				var reasonTd = el('td');
				reasonTd.appendChild(reasonNode(row));
				tr.appendChild(reasonTd);
				tbody.appendChild(tr);
			});
			state.first = rows[0].id;
			state.last = rows[rows.length - 1].id;
			newerBtn.disabled = !data.newer;
			olderBtn.disabled = !data.older;
			pager.hidden = !data.newer && !data.older;
			if (fit) fit.refit();
		}

		function load(cursor) {
			if (state.busy) {
				return;
			}
			state.busy = true;
			var data = {
				product: state.product || '',
				person: person.value,
				source: source.value,
				from: from.value,
				to: to.value
			};
			if (cursor) {
				data[cursor.key] = cursor.id;
			}
			request('brikpanel_sh_list', data)
				.then(function (res) {
					if (state.product && res.product_name && !picked) {
						picked = res.product_name;
						search.value = picked;
					}
					render(res);
				})
				.catch(function () { message(t.error); })
				.then(function () { state.busy = false; });
		}

		function reload() {
			state.first = 0;
			state.last = 0;
			message(t.loading);
			load(null);
		}

		[person, source, from, to].forEach(function (input) {
			input.addEventListener('change', reload);
		});
		olderBtn.addEventListener('click', function () {
			if (state.last) load({ key: 'before', id: state.last });
		});
		newerBtn.addEventListener('click', function () {
			if (state.first) load({ key: 'after', id: state.first });
		});

		// The product filter: type, pick from the list; clearing the box
		// shows every product again.
		var timer = null;
		function closeList() {
			list.hidden = true;
			list.textContent = '';
			search.setAttribute('aria-expanded', 'false');
		}
		function pick(product) {
			state.product = product ? product.id : 0;
			picked = product ? product.name : '';
			search.value = picked;
			closeList();
			reload();
		}
		function showList(products) {
			list.textContent = '';
			if (!products.length) {
				list.appendChild(el('div', { className: 'brikpanel-sh-product-empty' }, t.no_products));
			}
			products.forEach(function (product) {
				var option = el('button', { type: 'button', role: 'option', className: 'brikpanel-sh-product-option' }, product.name);
				option.addEventListener('mousedown', function (event) { event.preventDefault(); });
				option.addEventListener('click', function () { pick(product); });
				list.appendChild(option);
			});
			list.hidden = false;
			search.setAttribute('aria-expanded', 'true');
		}
		search.addEventListener('input', function () {
			clearTimeout(timer);
			var term = search.value.trim();
			if (!term) {
				closeList();
				if (state.product) pick(null);
				return;
			}
			if (term.length < 2) {
				closeList();
				return;
			}
			timer = setTimeout(function () {
				request('brikpanel_sh_products', { term: term })
					.then(function (data) {
						if (search.value.trim() === term) showList(data.products || []);
					})
					.catch(closeList);
			}, 250);
		});
		search.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') {
				closeList();
			} else if (event.key === 'Enter') {
				event.preventDefault();
				var first = list.querySelector('.brikpanel-sh-product-option');
				if (first) first.click();
			} else if (event.key === 'ArrowDown') {
				var option = list.querySelector('.brikpanel-sh-product-option');
				if (option) {
					event.preventDefault();
					option.focus();
				}
			}
		});
		list.addEventListener('keydown', function (event) {
			var current = document.activeElement;
			if (event.key === 'ArrowDown' && current && current.nextElementSibling) {
				event.preventDefault();
				current.nextElementSibling.focus();
			} else if (event.key === 'ArrowUp') {
				event.preventDefault();
				if (current && current.previousElementSibling) current.previousElementSibling.focus();
				else search.focus();
			} else if (event.key === 'Escape') {
				closeList();
				search.focus();
			}
		});
		search.addEventListener('blur', function () {
			setTimeout(function () {
				if (!list.contains(document.activeElement)) {
					closeList();
					if (search.value.trim() !== picked) search.value = picked;
				}
			}, 150);
		});

		reload();
	}

	// =========================================================================
	// The product editor's window
	// =========================================================================

	var dialog = null;

	function buildDialog() {
		dialog = el('dialog', { className: 'brikpanel-sh-dialog', 'aria-labelledby': 'brikpanel-sh-dialog-title' });
		var head = el('div', { className: 'brikpanel-sh-dialog__head' });
		var titles = el('div', { className: 'brikpanel-sh-dialog__titles' });
		titles.appendChild(el('h2', { id: 'brikpanel-sh-dialog-title' }, t.title));
		titles.appendChild(el('p', { className: 'brikpanel-sh-dialog__sub' }));
		head.appendChild(titles);
		var close = el('button', { type: 'button', className: 'brikpanel-sh-dialog__close', 'aria-label': t.close || '' }, '×'); // i18n-ignore: close sign; the button's name is aria-label.
		close.addEventListener('click', function () { dialog.close(); });
		head.appendChild(close);
		dialog.appendChild(head);

		var body = el('div', { className: 'brikpanel-sh-dialog__body' });
		body.appendChild(el('ol', { className: 'brikpanel-sh-feed' }));
		body.appendChild(el('p', { className: 'brikpanel-sh-dialog__status', 'aria-live': 'polite' }));
		dialog.appendChild(body);

		var foot = el('div', { className: 'brikpanel-sh-dialog__foot' });
		var more = el('button', { type: 'button', className: 'brikpanel-btn brikpanel-btn--secondary brikpanel-sh-more' }, t.more);
		more.hidden = true;
		foot.appendChild(more);
		dialog.appendChild(foot);

		// A click on the dimmed area outside the window closes it.
		dialog.addEventListener('click', function (event) {
			if (event.target === dialog) dialog.close();
		});
		document.body.appendChild(dialog);
		return dialog;
	}

	function openWindow(trigger) {
		var d = dialog || buildDialog();
		var feed = d.querySelector('.brikpanel-sh-feed');
		var status = d.querySelector('.brikpanel-sh-dialog__status');
		var more = d.querySelector('.brikpanel-sh-more');
		var sub = d.querySelector('.brikpanel-sh-dialog__sub');
		var query = {
			product: trigger.getAttribute('data-bp-sh-product') || '',
			holder: trigger.getAttribute('data-bp-sh-holder') || ''
		};
		var last = 0;
		var busy = false;
		var title = trigger.getAttribute('data-bp-sh-title') || '';
		sub.textContent = title;
		feed.textContent = '';
		more.hidden = true;
		status.textContent = t.loading;

		function item(row) {
			var li = el('li', { className: 'brikpanel-sh-feed__item' + (row.note ? ' is-note' : '') });
			var meta = el('div', { className: 'brikpanel-sh-feed__meta' });
			meta.appendChild(el('span', { className: 'brikpanel-sh-date' }, row.date));
			if (!row.note) meta.appendChild(el('span', { className: 'brikpanel-sh-who' }, row.who));
			li.appendChild(meta);
			if (row.note) {
				li.appendChild(el('div', { className: 'brikpanel-sh-note-text' }, row.reason));
				return li;
			}
			var line = el('div', { className: 'brikpanel-sh-feed__line' });
			line.appendChild(changeNode(row));
			line.appendChild(reasonNode(row));
			li.appendChild(line);
			// The product's name is the window's title: a row names only a
			// variation (a variable product's window lists all of them).
			if (!query.holder && row.product && row.product !== title) {
				li.appendChild(el('div', { className: 'brikpanel-sh-feed__product' }, row.product));
			}
			return li;
		}

		function page() {
			if (busy) return;
			busy = true;
			more.disabled = true;
			var data = { product: query.product, holder: query.holder };
			if (last) data.before = last;
			request('brikpanel_sh_list', data)
				.then(function (res) {
					var rows = res.rows || [];
					rows.forEach(function (row) { feed.appendChild(item(row)); });
					if (rows.length) last = rows[rows.length - 1].id;
					status.textContent = feed.children.length ? '' : t.empty;
					more.hidden = !res.older;
				})
				.catch(function () { status.textContent = t.error; })
				.then(function () {
					busy = false;
					more.disabled = false;
				});
		}

		more.onclick = page;
		if (typeof d.showModal === 'function') {
			d.showModal();
		} else {
			d.setAttribute('open', '');
		}
		page();
	}

	function initWindow() {
		document.addEventListener('click', function (event) {
			var trigger = event.target && event.target.closest ? event.target.closest('.brikpanel-sh-link') : null;
			if (!trigger) return;
			event.preventDefault();
			openWindow(trigger);
		});
	}

	function boot() {
		if (cfg.mode === 'page') {
			initPage();
		} else {
			initWindow();
		}
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
