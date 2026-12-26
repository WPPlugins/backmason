/* Trasloco - pagina in bacheca. Niente librerie: fetch e DOM. */
(function () {
	'use strict';
	var T = window.Trasloco || {};
	var $ = function (id) { return document.getElementById(id); };
	var occupato = false;
	var scelto = null;

	function esc(s) {
		return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}
	function mb(b) { return (b / 1048576).toLocaleString(T.lingua, { maximumFractionDigits: 1 }) + ' MB'; }
	// testi tradotti da PHP (includes/Testi.php): la chiave e' la frase inglese
	function t(frase) {
		var v = Array.prototype.slice.call(arguments, 1), i = 0;
		return String((T.testi && T.testi[frase]) || frase).replace(/%(?:(\d)\$)?s/g, function (m, n) { return v[n ? n - 1 : i++]; });
	}

	function ajax(azione, dati, file) {
		var fd = new FormData();
		fd.append('action', 'trasloco_' + azione);
		fd.append('nonce', T.nonce);
		Object.keys(dati || {}).forEach(function (k) { fd.append(k, dati[k]); });
		if (file) { fd.append('pezzo', file, 'pezzo'); }
		return fetch(T.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
			return r.json().catch(function () { throw new Error(t('Invalid answer from the server (%s).', r.status)); });
		});
	}

	function mostraScheda(nome) {
		document.querySelectorAll('.trasloco-scheda').forEach(function (s) { s.hidden = s.id !== 'trasloco-' + nome; });
		document.querySelectorAll('.nav-tab').forEach(function (a) { a.classList.toggle('nav-tab-active', a.dataset.scheda === nome); });
		if (nome === 'backup') { elenco(); }
		if (nome === 'registro') { registro(); }
		if (nome === 'cloud') { campiCloud(); coda(); }
	}

	function stato(msg, perc) {
		$('tr-lavoro').hidden = false;
		$('tr-messaggio').textContent = msg;
		$('tr-riempimento').style.width = Math.max(0, Math.min(100, perc || 0)) + '%';
	}
	function esito(html, errore) {
		var e = $('tr-esito');
		e.hidden = false;
		e.className = 'notice ' + (errore ? 'notice-error' : 'notice-success');
		e.innerHTML = '<p>' + html + '</p>';
	}

	/** Esegue i passi di un lavoro (admin-ajax) fino alla fine. */
	function lavora(id, token, titolo) {
		return new Promise(function (ok, ko) {
			var tentativi = 0;
			function uno() {
				var dati = new URLSearchParams();
				dati.append('id', id);
				dati.append('token', token);
				fetch(T.passo, { method: 'POST', body: dati, credentials: 'omit' }).then(function (r) { return r.json(); }).then(function (r) {
					tentativi = 0;
					if (r.errore) { ko(new Error(r.errore)); return; }
					if (r.occupato) { setTimeout(uno, 1500); return; }
					stato(titolo + ': ' + (r.messaggio || ''), r.percento);
					if (r.finito) { ok(r.esito || {}); } else { setTimeout(uno, 50); }
				}).catch(function (e) {
					// una richiesta persa (timeout, connessione): si riprova; lo stato sul server e' al sicuro
					if (++tentativi <= 5) { stato(titolo + ': ' + t('retrying...'), 0); setTimeout(uno, 3000 * tentativi); } else { ko(e); }
				});
			}
			uno();
		});
	}

	// senza argomenti = backup intero (la copia di sicurezza prima di un'importazione non deve saltare niente)
	function esporta(password, senzaMedia, senzaRevisioni, senzaPlugin, senzaTemi) {
		var richiesta = { password: password || '', senzaMedia: senzaMedia ? 1 : '', senzaRevisioni: senzaRevisioni ? 1 : '',
			senzaPlugin: senzaPlugin ? 1 : '', senzaTemi: senzaTemi ? 1 : '' };
		return ajax('esporta', richiesta).then(function (r) {
			if (r.errore) { throw new Error(r.errore); }
			return lavora(r.id, r.token, t('Exporting')).then(function (e) { e.nomeFile = r.file; return e; });
		});
	}

	function blocca(si) {
		occupato = si;
		document.querySelectorAll('.trasloco button').forEach(function (b) { b.disabled = si || (b.id === 'tr-importa' && !$('tr-conferma').checked); });
	}

	function elenco() {
		ajax('elenco').then(function (r) {
			var righe = (r.backup || []).map(function (b) {
				var n = encodeURIComponent(b.nome);
				return '<tr><td>' + esc(b.nome) + (b.nota ? '<br><em>' + esc(b.nota) + '</em>' : '') + (b.bloccato ? ' <strong>(' + t('locked') + ')</strong>' : '') + '</td><td>' + mb(b.byte) + '</td><td>' + new Date(b.data * 1000).toLocaleString(T.lingua) + '</td><td>' +
					'<a class="button" href="' + T.scarica + '&nome=' + n + '">' + t('Download') + '</a> ' +
					'<button class="button tr-scegli" data-nome="' + esc(b.nome) + '">' + t('Import this one') + '</button> ' +
					'<button class="button tr-cloud" data-nome="' + esc(b.nome) + '">' + t('To the cloud') + '</button> ' +
					'<button class="button tr-nota" data-nome="' + esc(b.nome) + '" data-nota="' + esc(b.nota) + '" data-bloccato="' + (b.bloccato ? 1 : '') + '">' + t('Note') + '</button> ' +
					'<button class="button tr-blocca" data-nome="' + esc(b.nome) + '" data-nota="' + esc(b.nota) + '" data-bloccato="' + (b.bloccato ? 1 : '') + '">' + (b.bloccato ? t('Unlock') : t('Lock')) + '</button> ' +
					(b.bloccato ? '' : '<a class="button tr-elimina" href="' + T.elimina + '&nome=' + n + '">' + t('Delete') + '</a>') + '</td></tr>';
			});
			$('tr-elenco').innerHTML = righe.length ? righe.join('') : '<tr><td colspan="4">' + t('No backups.') + '</td></tr>';
		});
	}

	function registro() {
		ajax('registro').then(function (r) {
			var righe = (r.righe || []).map(function (x) {
				return '<tr><td>' + esc(x.quando) + '</td><td' + (x.errore ? ' class="tr-errore"' : '') + '>' + esc(x.testo) + '</td></tr>';
			});
			$('tr-registro').innerHTML = righe.length ? righe.join('') : '<tr><td colspan="2">' + t('Nothing yet.') + '</td></tr>';
		});
	}

	function campiCloud() {
		var tipo = $('tr-cl-tipo').value;
		document.querySelectorAll('#trasloco-cloud [data-per]').forEach(function (r) {
			r.hidden = r.getAttribute('data-per').split(' ').indexOf(tipo) < 0;
		});
		$('tr-cl-remoti').hidden = tipo === '' || tipo === 'email';
	}

	var codaAperta = false;
	function coda() {
		if (codaAperta) { return; }
		codaAperta = true;
		ajax('cloud_passo').then(function (r) {
			codaAperta = false;
			var c = r.coda || [];
			$('tr-cl-coda').textContent = c.length ? t(c[0].azione === 'su' ? 'Uploading %s' : 'Downloading %s', c[0].nome) + ': ' + c[0].percento + '% ' +
				c[0].messaggio + (c.length > 1 ? ' (' + t('queued: %s', c.length - 1) + ')' : '') : '';
			if (c.length) { setTimeout(coda, c[0].messaggio ? 10000 : 500); }
		}).catch(function () { codaAperta = false; });
	}

	function accoda(azione, nome) {
		ajax('cloud_accoda', { azione: azione, nome: nome }).then(function (r) {
			if (r.errore) { throw new Error(r.errore); }
			esito(t(azione === 'su' ? 'Upload to the cloud started: %s (Cloud tab).' : 'Download started: %s (Cloud tab).', esc(nome)), false);
			coda();
		}).catch(function (e) { esito(esc(e.message), true); });
	}

	function scegli(nome, password) {
		scelto = nome;
		mostraScheda('importa');
		$('tr-scelto').hidden = false;
		$('tr-scelto-nome').textContent = nome;
		$('tr-anteprima').innerHTML = '<p>' + t('Reading...') + '</p>';
		ajax('info', { nome: nome, password: password || '' }).then(function (r) {
			if (r.errore) {
				$('tr-riga-password').hidden = !(r.serve_password || /assword/.test(r.errore));
				$('tr-anteprima').innerHTML = '<p class="tr-errore">' + esc(r.errore) + '</p>';
				return;
			}
			$('tr-riga-password').hidden = !r.cifrato;
			$('tr-anteprima').innerHTML = '<table class="widefat"><tbody>' +
				'<tr><th>' + t('Source site') + '</th><td>' + esc(r.sito) + '</td></tr>' +
				'<tr><th>' + t('Format') + '</th><td>' + esc(r.formato) + (r.cifrato ? ' (' + t('encrypted') + ')' : '') + '</td></tr>' +
				'<tr><th>WordPress / PHP</th><td>' + esc(r.wordpress) + ' / ' + esc(r.php) + '</td></tr>' +
				'<tr><th>' + t('Contents') + '</th><td>' + t('%1$s files (%2$s), %3$s active plugins, theme %4$s', r.file, mb(r.byteFile), r.plugin, esc(r.tema)) + '</td></tr>' +
				'</tbody></table>' +
				'<ul class="tr-controlli">' + (r.controlli || []).map(function (c) {
					return '<li class="tr-' + esc(c.livello) + '">' + ({ ok: '\u2713', attenzione: '!', no: '\u2717' }[c.livello] || '') + ' ' + esc(c.testo) + '</li>';
				}).join('') + '</ul>';
		});
	}

	function carica() {
		var f = $('tr-file').files[0];
		if (!f) { return; }
		if (!/\.(trasloco|wpress)$/i.test(f.name)) { esito(t('Only .trasloco or .wpress files can be uploaded.'), true); return; }
		var pezzo = parseInt(T.pezzo, 10) || 2097152;   // wp_localize_script passa tutto come testo
		var nome = f.name.replace(/[^A-Za-z0-9._-]/g, '-');
		blocca(true);
		var off = 0;
		var b = new Uint8Array(16);
		window.crypto.getRandomValues(b);
		var uid = Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
		function avanti() {
			var fine = Math.min(f.size, off + pezzo);
			stato(t('Uploading: %1$s of %2$s', mb(off), mb(f.size)), 100 * off / f.size);
			return ajax('carica', { nome: nome, carica: uid, offset: off, fine: fine >= f.size ? 1 : '' }, f.slice(off, fine)).then(function (r) {
				if (r.errore) { throw new Error(r.errore); }
				off = fine;
				if (r.fatto) { return r.nome; }
				return avanti();
			});
		}
		avanti().then(function (n) {
			blocca(false);
			stato(t('Uploaded.'), 100);
			scegli(n);
		}).catch(function (e) { blocca(false); esito(esc(e.message), true); });
	}

	function importa() {
		if (!scelto || !$('tr-conferma').checked) { return; }
		var password = $('tr-password-imp').value;
		var solo = Array.prototype.filter.call($('tr-parti').querySelectorAll('input'), function (x) { return x.checked; })
			.map(function (x) { return x.value; }).join(',');
		if (!solo) { esito(t('Choose what to restore.'), true); return; }
		blocca(true);
		$('tr-esito').hidden = true;
		var prima = Promise.resolve(null);
		if ($('tr-backup-prima').checked) {
			prima = esporta('', false, false, false, false);
		}
		prima.then(function (b) {
			var richiesta = { nome: scelto, password: password, conferma: 1, solo: solo };
			return ajax('importa', richiesta).then(function (r) {
				if (r.errore) { throw new Error(r.errore); }
				return lavora(r.id, r.token, t('Importing')).then(function (e) { e.backup = b; return e; });
			});
		}).then(function (e) {
			stato(t('Import finished.'), 100);
			var avvisi = (e.avvisi || []).concat((e.sospetti || []).length ? [t('%s PHP files found in uploads were NOT restored (they are still inside the backup file you imported)', e.sospetti.length)] : []);
			var conDb = $('tr-parti').querySelector('input[value=database]').checked;
			esito('<strong>' + t('Site imported.') + '</strong> ' + (e.backup ? t('The backup of the previous site is %s.', esc(e.backup.nomeFile)) + ' ' : '') +
				(conDb ? t('Users are now those of the imported site:') + ' <a href="' + esc(T.login) + '">' + t('log in again') + '</a>.' : t('The database was not touched.')) +
				(avvisi.length ? '<br>' + t('Good to know:') + ' ' + avvisi.map(esc).join('; ') : ''), false);
		}).catch(function (e) { blocca(false); esito(t('Import failed: %s', esc(e.message)), true); });
	}

	document.addEventListener('DOMContentLoaded', function () {
		if (!$('tr-esporta')) { return; }
		document.querySelectorAll('[data-scheda]').forEach(function (a) {
			a.addEventListener('click', function (ev) { ev.preventDefault(); if (!occupato) { mostraScheda(a.dataset.scheda); } });
		});
		var iniziale = (location.hash || '').replace('#', '') || (new URLSearchParams(location.search).get('scheda')) || 'esporta';
		mostraScheda(document.querySelector('.nav-tab[data-scheda="' + iniziale.replace(/[^a-z-]/g, '') + '"]') ? iniziale : 'esporta');
		$('tr-esporta').addEventListener('click', function () {
			blocca(true);
			$('tr-esito').hidden = true;
			esporta($('tr-password-esp').value, $('tr-senza-media').checked, $('tr-senza-revisioni').checked, $('tr-senza-plugin').checked, $('tr-senza-temi').checked).then(function (e) {
				blocca(false);
				stato(t('Export finished.'), 100);
				esito('<strong>' + t('Exported:') + '</strong> ' + esc(e.file) + ' (' + mb(e.byte) + '). <a href="' + T.scarica + '&nome=' + encodeURIComponent(e.file) + '">' + t('Download') + '</a>' +
					(((e.conteggi || {}).viste || []).length ? '<br>' + t('Good to know: database views not exported:') + ' ' + e.conteggi.viste.map(esc).join(', ') : ''), false);
			}).catch(function (e) { blocca(false); esito(t('Export failed: %s', esc(e.message)), true); });
		});
		$('tr-prova').addEventListener('click', function () {
			if (!scelto) { return; }
			var nome = scelto, password = $('tr-password-imp').value;
			blocca(true);
			$('tr-esito').hidden = true;
			(function giro(id) {
				return ajax('prova', { nome: nome, password: password, id: id }).then(function (r) {
					if (r.errore) { throw new Error(r.errore); }
					if (r.finito) { return r; }
					if (r.occupato) { return new Promise(function (ok) { setTimeout(ok, 3000); }).then(function () { return giro(r.id); }); }
					stato(r.messaggio, r.percento);
					return giro(r.id);
				});
			})('').then(function () {
				blocca(false);
				stato(t('Test finished.'), 100);
				esito('<strong>' + t('The backup can be restored:') + '</strong> ' + t('files are intact and the database loaded without errors. Your site did not change.'), false);
			}).catch(function (e) { blocca(false); esito(t('Test failed: %s', esc(e.message)), true); });
		});
		$('tr-cl-tipo').addEventListener('change', campiCloud);
		$('tr-cl-salva').addEventListener('click', function () {
			var dati = { automatico: $('tr-cl-automatico').checked ? 1 : '', autofirmato: $('tr-cl-autofirmato').checked ? 1 : '' };
			var campi = ['tipo', 'endpoint', 'regione', 'bucket', 'chiave', 'segreto', 'host', 'porta', 'utente', 'password', 'impronta', 'cartella', 'tieni', 'email', 'limite'];
			campi.forEach(function (k) { dati[k] = $('tr-cl-' + k).value; });
			$('tr-cl-esito').textContent = t('Testing...');
			ajax('cloud_salva', dati).then(function (r) {
				$('tr-cl-esito').textContent = r.errore || r.messaggio;
				if (!r.errore) { $('tr-cl-impronta').value = r.impronta; }
			}).catch(function (e) { $('tr-cl-esito').textContent = e.message; });
		});
		$('tr-cl-collega').addEventListener('click', function () {
			var bottone = this, fuori = $('tr-cl-codice');
			function fine(testo) { bottone.disabled = false; fuori.textContent = testo; }
			function chiedi(secondi) {
				setTimeout(function () {
					ajax('cloud_collega_passo').then(function (r) {
						if (r.errore) { fine(r.errore); } else if (r.fatto) { fine(t('Account connected.')); } else { chiedi(r.passo); }
					}).catch(function (e) { fine(e.message); });
				}, secondi * 1000);
			}
			bottone.disabled = true;
			fuori.textContent = t('Asking for a code...');
			ajax('cloud_collega').then(function (r) {
				if (r.errore) { fine(r.errore); return; }
				var dove = /^https?:\/\//.test(r.dove) ? r.dove : '';
				fuori.innerHTML = t('Open %s and enter this code:', '<a href="' + esc(dove) + '" target="_blank" rel="noopener noreferrer">' + esc(r.dove) + '</a>') + ' <strong>' + esc(r.codice) + '</strong>';
				chiedi(r.passo);
			}).catch(function (e) { fine(e.message); });
		});
		$('tr-cl-vedi').addEventListener('click', function () {
			$('tr-cl-elenco').innerHTML = t('<li>Reading...</li>');
			ajax('cloud_elenco').then(function (r) {
				if (r.errore) { throw new Error(r.errore); }
				$('tr-cl-elenco').innerHTML = r.file.length ? r.file.map(function (f) {
					return '<li>' + esc(f.nome) + ' (' + esc(f.peso) + ') <button class="button button-small" data-giu="' + esc(f.nome) + '">' + t('Download') + '</button></li>';
				}).join('') : '<li>' + t('Nothing.') + '</li>';
			}).catch(function (e) { $('tr-cl-elenco').innerHTML = '<li>' + esc(e.message) + '</li>'; });
		});
		$('tr-cl-elenco').addEventListener('click', function (ev) {
			var n = ev.target.getAttribute('data-giu');
			if (n) { accoda('giu', n); }
		});
		$('tr-pr-salva').addEventListener('click', function () {
			ajax('programma', {
				frequenza: $('tr-pr-frequenza').value, ora: $('tr-pr-ora').value, tieni: $('tr-pr-tieni').value, email: $('tr-pr-email').value,
				sempre: $('tr-pr-sempre').checked ? 1 : '', senzaMedia: $('tr-pr-senza-media').checked ? 1 : ''
			}).then(function (r) {
				if (r.errore) { throw new Error(r.errore); }
				$('tr-pr-prossima').textContent = r.prossima ? t('Next backup: %s', r.prossima) : t('Automatic backups are off.');
			}).catch(function (e) { esito(esc(e.message), true); });
		});
		$('tr-carica').addEventListener('click', carica);
		$('tr-conferma').addEventListener('change', function () { $('tr-importa').disabled = occupato || !this.checked; });
		$('tr-importa').addEventListener('click', importa);
		$('tr-prova-password').addEventListener('click', function () { if (scelto) { scegli(scelto, $('tr-password-imp').value); } });
		$('tr-elenco').addEventListener('click', function (ev) {
			var su = ev.target.closest('.tr-cloud');
			if (su) { accoda('su', su.dataset.nome); return; }
			var m = ev.target.closest('.tr-nota, .tr-blocca');
			if (m) {
				var nota = m.dataset.nota || '';
				var bloccato = !!m.dataset.bloccato;
				if (m.classList.contains('tr-nota')) {
					nota = window.prompt(t('Note for this backup:'), nota);
					if (nota === null) { return; }
				} else {
					bloccato = !bloccato;
				}
				ajax('nota', { nome: m.dataset.nome, nota: nota, bloccato: bloccato ? 1 : '' }).then(function (r) {
					if (r.errore) { esito(esc(r.errore), true); }
					elenco();
				});
				return;
			}
			var b = ev.target.closest('.tr-scegli');
			if (b) { scegli(b.dataset.nome); }
			var el = ev.target.closest('.tr-elimina');
			if (el && !window.confirm(t('Delete this backup? This cannot be undone.'))) { ev.preventDefault(); }
		});
	});
})();
