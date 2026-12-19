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
	var startCount = null;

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
		if (add) {
			var limit = cfg.max > 0 ? cfg.max : Infinity;
			if (typeof cfg.room === 'number' && cfg.room >= 0) {
				limit = Math.min(limit, cfg.room);
			}
			add.hidden = count >= limit;
		}
		var roomMsg = form.querySelector('[data-owlm-room-msg]');
		if (roomMsg && typeof cfg.room === 'number' && cfg.room >= 0) {
			if (startCount === null) {
				startCount = count;
			}
			var free = Math.max(0, cfg.room - count);
			var cap = roomMsg.getAttribute('data-cap');
			var wasFull = cfg.room - startCount <= 0;
			roomMsg.textContent = free
				? 'Du kan lägga till ' + free + ' lyftare till. Tävlingen tar emot ' + cap + ' lyftare.'
				: (wasFull
					? 'Fler lyftare får inte plats. Tävlingen tar emot ' + cap + ' lyftare.'
					: 'Nu har ni tagit de sista platserna. Tävlingen tar emot ' + cap + ' lyftare.');
			roomMsg.classList.toggle('owlm-spots--full', !free && wasFull);
			roomMsg.classList.toggle('owlm-spots--few', !free && !wasFull);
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

	/* Sök i licenslistan */
	function fold(t) {
		return (t || '').toLowerCase().replace(/\s+/g, ' ').trim();
	}
	function ownClub() {
		var pick = form.querySelector('[name="club_pick"]');
		if (!pick) {
			return '';
		}
		if (pick.value === '__annan') {
			var other = form.querySelector('[name="club_other"]');
			return other ? other.value : '';
		}
		return pick.value;
	}
	function initSearch(row) {
		var sel = row.querySelector('[data-owlm-search-club]');
		if (!sel || sel.getAttribute('data-init')) {
			return;
		}
		sel.setAttribute('data-init', '1');
		var own = fold(ownClub());
		for (var i = 0; i < sel.options.length; i++) {
			if (own && fold(sel.options[i].value) === own) {
				sel.value = sel.options[i].value;
			}
		}
	}
	var searchTimers = new WeakMap();
	var hitData = new WeakMap();
	function search(row) {
		var box = row && row.querySelector('[data-owlm-search]');
		var kind = box ? box.getAttribute('data-owlm-search') : '';
		var baseUrl = kind === 'judge' ? cfg.judgeUrl : cfg.searchUrl;
		if (!box || !baseUrl) {
			return;
		}
		initSearch(row);
		var q = box.querySelector('[data-owlm-search-q]').value.trim();
		var club = box.querySelector('[data-owlm-search-club]').value;
		var hits = box.querySelector('[data-owlm-hits]');
		var nohit = box.querySelector('[data-owlm-nohit]');
		clearTimeout(searchTimers.get(box));
		if (q.length < 3) {
			hits.innerHTML = '';
			nohit.hidden = true;
			return;
		}
		searchTimers.set(box, setTimeout(function () {
			var url = baseUrl + (baseUrl.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q) + '&club=' + encodeURIComponent(club);
			fetch(url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
				.then(function (r) { return r.ok ? r.json() : null; })
				.then(function (data) {
					if (!data) {
						return;
					}
					hits.innerHTML = '';
					(data.hits || []).forEach(function (h) {
						var li = document.createElement('li');
						var b = document.createElement('button');
						b.type = 'button';
						b.className = 'owlm-hit';
						b.setAttribute('data-owlm-hit', '');
						var strong = document.createElement('strong');
						strong.textContent = h.first_name + ' ' + h.last_name;
						var small = document.createElement('small');
						small.textContent = kind === 'judge'
							? [h.level, h.club, h.judge_nr].filter(Boolean).join(' · ')
							: [h.club, h.birth_year ? 'född ' + h.birth_year : ''].filter(Boolean).join(' · ');
						b.appendChild(strong);
						b.appendChild(small);
						hitData.set(b, h);
						li.appendChild(b);
						hits.appendChild(li);
					});
					var none = !(data.hits || []).length;
					nohit.hidden = !none;
					nohit.querySelector('[data-owlm-nohit-msg]').textContent = box.getAttribute(data.listLoaded ? 'data-msg-none' : 'data-msg-empty');
					var tip = nohit.querySelector('[data-owlm-tip]');
					if (tip) {
						tip.remove();
					}
					if (none && club && data.listLoaded) {
						var p = document.createElement('p');
						p.setAttribute('data-owlm-tip', '');
						p.textContent = kind === 'judge' ? 'Tips: välj Alla föreningar om domaren tillhör en annan förening.' : 'Tips: välj Alla föreningar om lyftaren har licens i en annan förening.';
						nohit.insertBefore(p, nohit.querySelector('[data-owlm-manual]'));
					}
				})
				.catch(function () {});
		}, 300));
	}
	function pickJudge(row, h) {
		var set = function (field, val) {
			var el = row.querySelector('input[name$="[' + field + ']"]');
			if (el && val) {
				el.value = val;
			}
		};
		set('judge_nr', h.judge_nr);
		set('first_name', h.first_name);
		set('last_name', h.last_name);
		var name = row.querySelector('[data-owlm-name]');
		if (name) {
			name.textContent = h.first_name + ' ' + h.last_name;
		}
		var level = row.querySelector('[data-owlm-level]');
		if (level && h.level) {
			level.textContent = h.level;
			level.hidden = false;
		}
		row.querySelector('[data-owlm-search]').remove();
		var email = row.querySelector('input[name$="[email]"]');
		if (email) {
			email.focus();
		}
	}

	/* Tävlings-PB från STF:s resultatportal */
	function rowVal(row, sel) {
		var el = row.querySelector(sel);
		return el ? el.value.trim() : '';
	}
	var MONTHS = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
	function niceDate(iso) {
		var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
		return m ? parseInt(m[3], 10) + ' ' + MONTHS[parseInt(m[2], 10) - 1] + ' ' + m[1] : (iso || '');
	}
	function showSuggest(row, last) {
		var box = row.querySelector('[data-owlm-suggest]');
		if (!box) {
			return;
		}
		box.innerHTML = '';
		if (!last || (!last.snatch && !last.cj)) {
			box.hidden = true;
			return;
		}
		var p = document.createElement('span');
		var parts = [];
		if (last.snatch) { parts.push(last.snatch + ' i ryck'); }
		if (last.cj) { parts.push(last.cj + ' i stöt'); }
		p.textContent = 'Senast: ' + last.name + ', ' + niceDate(last.date) + '. Öppnade på ' + parts.join(' och ') + '.';
		box.appendChild(p);
		var sn = row.querySelector('[data-owlm-sn]');
		var cj = row.querySelector('[data-owlm-cj]');
		if (sn && cj && !sn.disabled) {
			var use = document.createElement('button');
			use.type = 'button';
			use.className = 'owlm-link';
			use.textContent = 'Använd';
			use.addEventListener('click', function () {
				if (last.snatch) { sn.value = last.snatch; }
				if (last.cj) { cj.value = last.cj; }
				sn.dispatchEvent(new Event('input', { bubbles: true }));
				cj.dispatchEvent(new Event('input', { bubbles: true }));
				use.remove();
			});
			box.appendChild(document.createTextNode(' '));
			box.appendChild(use);
		}
		box.hidden = false;
	}
	function fetchPb(row) {
		var msg = row.querySelector('[data-owlm-pb-msg]');
		var first = rowVal(row, '[data-owlm-first]');
		var last = rowVal(row, '[data-owlm-last]');
		if (!cfg.pbUrl || (!first && !last)) {
			return Promise.resolve('skip');
		}
		if (msg) {
			msg.textContent = 'Hämtar...';
		}
		var url = cfg.pbUrl + (cfg.pbUrl.indexOf('?') === -1 ? '?' : '&') +
			'license=' + encodeURIComponent(rowVal(row, '[data-owlm-license]')) +
			'&first=' + encodeURIComponent(first) + '&last=' + encodeURIComponent(last) +
			'&birth=' + encodeURIComponent(rowVal(row, '[data-owlm-birth]'));
		return fetch(url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (d) {
				if (!d || d.error) {
					if (msg) { msg.textContent = d && d.error ? d.error : 'Det gick inte att hämta just nu.'; }
					return 'error';
				}
				if (!d.found) {
					if (msg) { msg.textContent = 'Inga tidigare resultat hittades.'; }
					return 'none';
				}
				showSuggest(row, d.last);
				var changed = 0;
				[['pb_snatch', d.snatch], ['pb_cj', d.cj], ['pb_total', d.total]].forEach(function (p) {
					var el = row.querySelector('input[name$="[' + p[0] + ']"]');
					if (el && p[1] && (!el.value || parseInt(el.value, 10) < p[1])) {
						el.value = p[1];
						el.classList.add('owlm-filled');
						changed++;
					}
				});
				var det = row.querySelector('details.owlm-pb');
				if (changed && det) {
					det.open = true;
				}
				if (msg) {
					var where = d.total_at ? ' Bästa total ' + d.total + ' kg, ' + d.total_at + '.' : '';
					msg.textContent = (changed ? 'Ifyllt.' : 'Redan ifyllt.') + where;
				}
				return changed ? 'changed' : 'same';
			})
			.catch(function () {
				if (msg) { msg.textContent = 'Det gick inte att hämta just nu.'; }
				return 'error';
			});
	}

	/* Fråga om en lyftare som finns i domarregistret ska döma */
	function showSlot(row, show) {
		row.querySelectorAll('[data-owlm-slot]').forEach(function (el) {
			el.hidden = !show;
		});
	}
	function judgeCheck(row, clubHint) {
		var box = row.querySelector('[data-owlm-judgeq]');
		var nr = row.querySelector('[data-owlm-judge]');
		if (!box || !nr || !cfg.judgeUrl || nr.value.trim() || row.getAttribute('data-owlm-judgeq-done')) {
			return;
		}
		var first = row.querySelector('[data-owlm-first]').value.trim();
		var last = row.querySelector('[data-owlm-last]').value.trim();
		if (!first || !last) {
			return;
		}
		var club = fold(clubHint || ownClub());
		var url = cfg.judgeUrl + (cfg.judgeUrl.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(first + ' ' + last) + '&club=';
		fetch(url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (data) {
				if (!data || nr.value.trim()) {
					return;
				}
				var match = (data.hits || []).filter(function (h) {
					return fold(h.first_name) === fold(first) && fold(h.last_name) === fold(last) &&
						(!club || !h.club || fold(h.club) === club);
				})[0];
				if (!match) {
					box.hidden = true;
					return;
				}
				var who = first + ' ' + last;
				var level = (match.level || 'domare').toLowerCase();
				box.innerHTML = '';
				var p = document.createElement('p');
				p.textContent = who + ' är ' + level + ' (' + match.judge_nr + '). Ska ' + first + ' döma på tävlingen?';
				var yes = document.createElement('button');
				yes.type = 'button';
				yes.className = 'owlm-btn owlm-btn--primary';
				yes.textContent = 'Ja, ' + first + ' dömer';
				yes.addEventListener('click', function () {
					nr.value = match.judge_nr;
					row.setAttribute('data-owlm-judgeq-done', '1');
					box.hidden = true;
					showSlot(row, true);
					var r = row.querySelector('[data-owlm-slot] input:checked') || row.querySelector('[data-owlm-slot] input');
					if (r) {
						r.focus();
					}
				});
				var no = document.createElement('button');
				no.type = 'button';
				no.className = 'owlm-btn';
				no.textContent = 'Nej';
				no.addEventListener('click', function () {
					row.setAttribute('data-owlm-judgeq-done', '1');
					box.hidden = true;
				});
				box.appendChild(p);
				box.appendChild(yes);
				box.appendChild(no);
				box.hidden = false;
			})
			.catch(function () {});
	}

	function pickHit(row, h) {
		var set = function (sel, val) {
			var el = row.querySelector(sel);
			if (el && val) {
				el.value = val;
			}
		};
		set('[data-owlm-first]', h.first_name);
		set('[data-owlm-last]', h.last_name);
		var g = row.querySelector('[data-owlm-gender]');
		if (g && h.gender) {
			g.value = h.gender;
			setClasses(row);
		}
		var clubInput = row.querySelector('input[name$="[club]"]');
		if (clubInput && h.club && fold(h.club) !== fold(ownClub())) {
			clubInput.value = h.club;
		}
		var ordered = row.querySelector('input[name$="[license_ordered]"]');
		if (ordered) {
			ordered.checked = false;
		}
		var lic = row.querySelector('[data-owlm-license]');
		lic.value = h.license;
		setName(row);
		row.querySelector('[data-owlm-search]').remove();
		lookup(row, lic);
		judgeCheck(row, h.club);
		if (row.querySelector('[data-owlm-suggest]')) {
			fetchPb(row);
		}
		var sn = row.querySelector('[data-owlm-sn]');
		if (sn) {
			sn.focus();
		}
	}

	form.addEventListener('focusin', function (e) {
		if (e.target.matches('[data-owlm-search-q]')) {
			initSearch(e.target.closest('li'));
		}
	});
	form.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && e.target.matches('[data-owlm-search-q]')) {
			e.preventDefault();
			var first = e.target.closest('[data-owlm-search]').querySelector('[data-owlm-hit]');
			if (first) {
				first.click();
			}
		}
	});

	form.addEventListener('input', function (e) {
		if (e.target.matches('[data-owlm-search-q]')) {
			search(e.target.closest('li'));
			return;
		}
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
		} else if (e.target.matches('[data-owlm-judge]')) {
			showSlot(row, e.target.value.trim() !== '');
		}
	});

	form.addEventListener('change', function (e) {
		if (e.target.matches('[data-owlm-gender]')) {
			setClasses(e.target.closest('[data-owlm-lifter]'));
		} else if (e.target.matches('[data-owlm-first],[data-owlm-last]')) {
			judgeCheck(e.target.closest('[data-owlm-lifter]'));
		} else if (e.target.matches('[data-owlm-search-club]')) {
			search(e.target.closest('li'));
		}
	});

	form.addEventListener('click', function (e) {
		var hit = e.target.closest('[data-owlm-hit]');
		if (hit && hitData.has(hit)) {
			var hrow = hit.closest('li[data-owlm-lifter], li[data-owlm-official]');
			if (hrow.hasAttribute('data-owlm-official')) {
				pickJudge(hrow, hitData.get(hit));
			} else {
				pickHit(hrow, hitData.get(hit));
			}
			return;
		}
		if (e.target.closest('[data-owlm-manual]')) {
			var mrow = e.target.closest('li[data-owlm-lifter], li[data-owlm-official]');
			if (mrow.hasAttribute('data-owlm-official')) {
				mrow.querySelector('[data-owlm-search]').remove();
				mrow.querySelector('input[name$="[judge_nr]"]').focus();
				return;
			}
			var ord = mrow.querySelector('input[name$="[license_ordered]"]');
			if (ord) {
				ord.checked = true;
			}
			mrow.querySelector('[data-owlm-search]').remove();
			mrow.querySelector('[data-owlm-first]').focus();
			return;
		}
		if (e.target.closest('[data-owlm-add]')) {
			addRow(list, tpl, '[data-owlm-search-q],[data-owlm-license]');
		} else if (e.target.closest('[data-owlm-add-official]')) {
			addRow(officials, officialTpl, '[data-owlm-search-q],input:not([type=hidden])');
		} else if (e.target.closest('[data-owlm-pb]')) {
			fetchPb(e.target.closest('li'));
		} else if (e.target.closest('[data-owlm-pb-all]')) {
			var btn = e.target.closest('[data-owlm-pb-all]');
			var allMsg = form.querySelector('[data-owlm-pb-all-msg]');
			var rows = Array.prototype.slice.call(list.querySelectorAll('[data-owlm-lifter]'));
			var counts = { changed: 0, same: 0, none: 0, error: 0 };
			btn.disabled = true;
			rows.reduce(function (p, row) {
				return p.then(function () {
					return fetchPb(row).then(function (res) {
						if (counts[res] !== undefined) { counts[res]++; }
					});
				});
			}, Promise.resolve()).then(function () {
				btn.disabled = false;
				if (allMsg) {
					allMsg.textContent = counts.changed + ' lyftare fick PB ifyllt.' +
						(counts.same ? ' ' + counts.same + ' hade redan aktuellt PB.' : '') +
						(counts.none ? ' ' + counts.none + ' saknar tidigare resultat.' : '') +
						(counts.error ? ' Portalen svarade inte för ' + counts.error + '.' : '') +
						' Tryck Spara för att spara.';
				}
			});
		} else if (e.target.closest('[data-owlm-more-toggle]')) {
			var tg = e.target.closest('[data-owlm-more-toggle]');
			var more = tg.closest('li').querySelector('[data-owlm-more]');
			var open = more.hidden;
			more.hidden = !open;
			tg.setAttribute('aria-expanded', open ? 'true' : 'false');
			tg.textContent = open ? 'Stäng' : 'Ändra';
		} else if (e.target.closest('[data-owlm-remove]')) {
			var row = e.target.closest('li');
			var who = row && row.querySelector('[data-owlm-name]') ? row.querySelector('[data-owlm-name]').textContent.trim() : '';
			if (row && window.confirm(who ? 'Ta bort ' + who + '? Det sparas när du trycker Spara.' : 'Ta bort raden?')) {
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

/* Översikt över anmälda: sortering och färg var n:e lyftare */
(function () {
	'use strict';
	var bar = document.querySelector('.owlm-sortbar');
	if (!bar) {
		return;
	}
	var tables = document.querySelectorAll('table[data-owlm-sortable]');
	var hint = document.querySelector('[data-owlm-band-hint]');
	var weights = { total: true, sn: true, cj: true };
	function sortBy(key) {
		tables.forEach(function (t) {
			var body = t.tBodies[0];
			var rows = Array.prototype.slice.call(body.rows);
			rows.sort(function (a, b) {
				var r;
				if (weights[key]) {
					r = (parseInt(a.dataset[key], 10) || 0) - (parseInt(b.dataset[key], 10) || 0);
				} else {
					r = (a.dataset[key] || '').localeCompare(b.dataset[key] || '', 'sv');
				}
				if (!r && key === 'club') {
					r = (parseInt(a.dataset.total, 10) || 0) - (parseInt(b.dataset.total, 10) || 0);
				}
				return r || (a.dataset.name || '').localeCompare(b.dataset.name || '', 'sv');
			});
			var band = parseInt(t.getAttribute('data-owlm-band'), 10) || 0;
			rows.forEach(function (row, i) {
				row.classList.toggle('owlm-band', !!band && !!weights[key] && Math.floor(i / band) % 2 === 1);
				body.appendChild(row);
			});
		});
		if (hint) {
			hint.hidden = !weights[key];
		}
		bar.querySelectorAll('[data-owlm-sort]').forEach(function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-owlm-sort') === key ? 'true' : 'false');
		});
	}
	bar.addEventListener('click', function (e) {
		var b = e.target.closest('[data-owlm-sort]');
		if (b) {
			sortBy(b.getAttribute('data-owlm-sort'));
		}
	});
}());
