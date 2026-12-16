/* Owl Manager – anmälningsformulär. Inga beroenden. */

/* Föreningsval: visa textfältet när man väljer Annan förening. */
(function () {
	'use strict';
	document.querySelectorAll('[data-owlm-club]').forEach(function (box) {
		var pick = box.querySelector('[data-owlm-club-pick]');
		var other = box.querySelector('[data-owlm-club-other]');
		var input = other && other.querySelector('input');
		if (!pick || !other || !input) {
			return;
		}
		pick.addEventListener('change', function () {
			var on = pick.value === '__annan';
			other.hidden = !on;
			input.required = on;
			if (on) {
				input.focus();
			}
		});
	});
})();

/* Flikarna Logga in / Skapa konto. */
(function () {
	'use strict';
	var box = document.querySelector('[data-owlm-auth]');
	if (!box) {
		return;
	}
	box.addEventListener('click', function (e) {
		var tab = e.target.closest('[data-owlm-tab]');
		if (!tab) {
			return;
		}
		var name = tab.getAttribute('data-owlm-tab');
		box.querySelectorAll('[data-owlm-tab]').forEach(function (t) {
			t.setAttribute('aria-selected', t === tab ? 'true' : 'false');
		});
		box.querySelectorAll('[data-owlm-panel]').forEach(function (p) {
			p.hidden = p.getAttribute('data-owlm-panel') !== name;
		});
		var first = box.querySelector('[data-owlm-panel="' + name + '"] input:not([type=hidden])');
		if (first) {
			first.focus();
		}
	});
})();

(function () {
	'use strict';

	var cfg = window.OWLM || {};
	var form = document.querySelector('.owlm-form[data-paid]');
	if (!form) {
		return;
	}

	var list = form.querySelector('[data-owlm-lifters]');
	var tpl = form.querySelector('[data-owlm-template]');
	var officials = form.querySelector('[data-owlm-officials]');
	var officialTpl = form.querySelector('[data-owlm-official-template]');
	var paid = parseInt(form.getAttribute('data-paid'), 10) || 0;
	var counter = Date.now();

	function addRow(container, template, focusSelector) {
		if (!container || !template) {
			return;
		}
		var html = template.innerHTML.replace(/__i__/g, 'n' + (counter++));
		container.insertAdjacentHTML('beforeend', html);
		var row = container.lastElementChild;
		update();
		var input = row.querySelector(focusSelector || 'input:not([type=hidden])');
		if (input) {
			input.focus();
		}
	}

	function renumber() {
		if (!list) {
			return;
		}
		list.querySelectorAll('[data-owlm-lifter]').forEach(function (row, i) {
			var no = row.querySelector('[data-owlm-no]');
			if (no) {
				no.textContent = (i + 1) + '.';
			}
		});
	}

	function update() {
		renumber();
		var count = list ? list.querySelectorAll('[data-owlm-lifter]').length : 0;
		var extraInput = form.querySelector('[data-owlm-extra]');
		var extra = extraInput ? Math.max(0, parseInt(extraInput.value, 10) || 0) : 0;
		var due = Math.max(0, count - paid) + extra;
		var countEl = form.querySelector('[data-owlm-count]');
		var dueEl = form.querySelector('[data-owlm-due]');
		var submit = form.querySelector('[data-owlm-submit]');
		if (countEl) {
			countEl.textContent = count;
		}
		if (dueEl) {
			dueEl.textContent = (due > 0 && cfg.price > 0)
				? 'Att betala: ' + due + ' × ' + cfg.price + ' kr = ' + (due * cfg.price) + ' kr'
				: '';
		}
		if (submit) {
			submit.textContent = (due > 0 && cfg.price > 0) ? 'Spara och gå till betalning' : 'Spara anmälan';
		}
		var add = form.querySelector('[data-owlm-add]');
		if (add && cfg.max > 0) {
			add.hidden = count >= cfg.max;
		}
	}

	function setTotal(row) {
		var sn = parseInt(row.querySelector('[data-owlm-sn]').value, 10) || 0;
		var cj = parseInt(row.querySelector('[data-owlm-cj]').value, 10) || 0;
		row.querySelector('[data-owlm-total]').textContent = (sn && cj) ? String(sn + cj) : '';
	}

	function setClasses(row) {
		var select = row.querySelector('[data-owlm-class]');
		var gender = row.querySelector('[data-owlm-gender]');
		if (!select || !gender || !cfg.classes) {
			return;
		}
		var current = select.value;
		var classes = cfg.classes[gender.value] || [];
		select.innerHTML = '<option value="">Välj</option>' + classes.map(function (c) {
			return '<option value="' + c + '"' + (c === current ? ' selected' : '') + '>' + c + ' kg</option>';
		}).join('');
	}

	function setName(row) {
		var el = row.querySelector('[data-owlm-name]');
		if (el) {
			el.textContent = [row.querySelector('[data-owlm-first]').value, row.querySelector('[data-owlm-last]').value].join(' ').trim();
		}
	}

	var timers = new WeakMap();
	function lookup(row, input) {
		var msg = row.querySelector('[data-owlm-license-msg]');
		var nr = input.value.replace(/\s+/g, '');
		clearTimeout(timers.get(input));
		if (nr.length < 3) {
			msg.textContent = '';
			return;
		}
		timers.set(input, setTimeout(function () {
			fetch(cfg.restUrl + encodeURIComponent(nr), {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce }
			}).then(function (r) {
				return r.ok ? r.json() : null;
			}).then(function (data) {
				if (!data) {
					return;
				}
				if (!data.found) {
					msg.textContent = data.listLoaded ? 'Finns inte i licenslistan. Kryssa i "Licens beställd" om licensen är på gång.' : '';
					msg.className = 'owlm-license-msg owlm-license-msg--warn';
					return;
				}
				msg.textContent = 'Hittad: ' + data.first_name + ' ' + data.last_name + (data.club ? ', ' + data.club : '');
				msg.className = 'owlm-license-msg owlm-license-msg--ok';
				var fill = function (sel, val) {
					var el = row.querySelector(sel);
					if (el && val && !el.value) {
						el.value = val;
					}
				};
				fill('[data-owlm-first]', data.first_name);
				fill('[data-owlm-last]', data.last_name);
				fill('[data-owlm-birth]', data.birth_date);
				var g = row.querySelector('[data-owlm-gender]');
				if (g && data.gender) {
					g.value = data.gender;
					setClasses(row);
				}
				setName(row);
			}).catch(function () {});
		}, 350));
	}

	form.addEventListener('input', function (e) {
		var row = e.target.closest('[data-owlm-lifter]');
		if (e.target.matches('[data-owlm-extra]')) {
			update();
		}
		if (!row) {
			return;
		}
		if (e.target.matches('[data-owlm-sn],[data-owlm-cj]')) {
			setTotal(row);
		} else if (e.target.matches('[data-owlm-license]')) {
			lookup(row, e.target);
		} else if (e.target.matches('[data-owlm-first],[data-owlm-last]')) {
			setName(row);
		}
	});

	form.addEventListener('change', function (e) {
		if (e.target.matches('[data-owlm-gender]')) {
			setClasses(e.target.closest('[data-owlm-lifter]'));
		}
	});

	form.addEventListener('click', function (e) {
		if (e.target.closest('[data-owlm-add]')) {
			addRow(list, tpl, '[data-owlm-license]');
		} else if (e.target.closest('[data-owlm-add-official]')) {
			addRow(officials, officialTpl);
		} else if (e.target.closest('[data-owlm-remove]')) {
			var row = e.target.closest('li');
			if (row && window.confirm('Ta bort raden?')) {
				row.remove();
				update();
			}
		}
	});

	var submitting = false;
	form.addEventListener('submit', function (e) {
		if (submitting) {
			e.preventDefault();
			return;
		}
		submitting = true;
		var btn = form.querySelector('[data-owlm-submit]');
		if (btn) {
			btn.disabled = true;
			btn.textContent = 'Sparar…';
		}
	});

	update();
})();
