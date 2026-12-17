/**
 * atelier.js — Interactions de « Mon atelier » (ADR-0040, lot 1)
 *
 * Chargé par templates/atelier/_layout.html.twig, sur toutes les pages de l'atelier.
 * Chaque partie ne fait rien si son balisage est absent de la page.
 *
 *   1. Visite guidée (3 écrans) ............ <dialog id="at-tour">
 *   2. Glisser-déposer du Kanban ............ [data-at-drop] / [data-at-drag]
 *   3. Menu « Étape » de la liste mobile ...  select[data-at-autosubmit]
 *   4. Notes enregistrées automatiquement ..  form[data-at-notes]
 *
 * Tout fonctionne aussi SANS JavaScript (formulaires classiques) : ce script
 * améliore l'expérience, il n'est pas indispensable.
 *
 * Sécurité : les appels fetch() envoient le jeton CSRF « atelier_ajax » (posé dans
 * <meta name="atelier-csrf">) dans l'en-tête X-CSRF-Token, et l'en-tête
 * X-Requested-With pour que le contrôleur réponde en JSON.
 */
(function () {
    'use strict';

    const csrfToken = document.querySelector('meta[name="atelier-csrf"]')?.getAttribute('content') || '';

    // ═══════════════════════════════════════════════════════════════════════
    // Utilitaires
    // ═══════════════════════════════════════════════════════════════════════

    /** Petit message flottant (erreur de déplacement, etc.). */
    const toastEl = document.getElementById('at-toast');
    let toastTimer = null;
    function toast(message, isError = false) {
        if (!toastEl) { return; }
        toastEl.textContent = message;
        toastEl.classList.toggle('at-toast--error', isError);
        toastEl.classList.add('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.remove('is-visible'), 4000);
    }

    /**
     * fetch() + JSON avec le jeton CSRF. Renvoie toujours un objet {ok: bool, ...},
     * même si le serveur ou le réseau échoue (jamais d'exception à attraper).
     */
    async function requestJson(url, body) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                data.ok = false;
                data.error = data.error || 'Le serveur a répondu avec une erreur (' + response.status + ').';
            }
            return data;
        } catch (e) {
            return {ok: false, error: 'Connexion impossible. Vérifie ta connexion internet.'};
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 1. Visite guidée
    // ═══════════════════════════════════════════════════════════════════════

    const tour = document.getElementById('at-tour');
    if (tour && typeof tour.showModal === 'function') {
        const steps = Array.from(tour.querySelectorAll('.at-tour__step'));
        const dots = Array.from(tour.querySelectorAll('.at-tour__dot'));
        const nextButton = tour.querySelector('[data-tour-next]');
        let current = 0;
        let reported = false;

        function show(index) {
            current = index;
            steps.forEach((step, i) => { step.hidden = i !== index; });
            dots.forEach((dot, i) => dot.classList.toggle('is-active', i === index));
            nextButton.textContent = index === steps.length - 1 ? 'C\'est parti' : 'Suivant →';
            tour.setAttribute('aria-labelledby', steps[index].querySelector('h2')?.id || '');
        }

        // Prévient le serveur une seule fois, quelle que soit la façon de fermer
        // (bouton, « Passer », touche Échap) : la visite ne reviendra pas.
        function markSeen() {
            if (reported) { return; }
            reported = true;
            fetch(tour.dataset.seenUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'X-CSRF-Token': csrfToken, 'X-Requested-With': 'XMLHttpRequest'},
            }).catch(() => { /* sans gravité : elle se rouvrira à la prochaine visite */ });
        }

        nextButton.addEventListener('click', () => {
            if (current < steps.length - 1) {
                show(current + 1);
            } else {
                tour.close();
            }
        });
        tour.querySelector('[data-tour-close]')?.addEventListener('click', () => tour.close());
        tour.addEventListener('close', markSeen);

        show(0);
        tour.showModal();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 2. Glisser-déposer du Kanban
    // ═══════════════════════════════════════════════════════════════════════
    //
    // Même technique que l'Espace projets (public/js/projects.js) : on gère les
    // « pointer events » nous-mêmes, car le glisser-déposer HTML5 natif ne marche
    // pas au doigt sur la plupart des téléphones et tablettes.
    //   - souris : le glisser démarre après 6 px de mouvement (un clic simple
    //              ouvre toujours la fiche) ;
    //   - doigt  : appui long de 350 ms ; un geste rapide fait défiler la page.
    //
    // Balisage (templates/atelier/applications.html.twig et _card.html.twig) :
    //   [data-at-drop data-stage="submitted"]           → zone de dépôt (une étape)
    //     [data-at-count]                               → compteur de la zone
    //     [data-at-drop-list]                           → conteneur des cartes
    //       [data-at-drag data-application-id data-move-url] → carte déplaçable

    const DRAG_THRESHOLD = 6;
    const LONG_PRESS_MS = 350;
    let drag = null;

    function zoneList(zone) {
        return zone.querySelector('[data-at-drop-list]') || zone;
    }

    function cardsOf(zone) {
        return Array.from(zoneList(zone).querySelectorAll(':scope > [data-at-drag]'));
    }

    function updateCounts() {
        document.querySelectorAll('[data-at-drop]').forEach((zone) => {
            const counter = zone.querySelector('[data-at-count]');
            if (counter) { counter.textContent = cardsOf(zone).length; }
        });
    }

    function startDrag(x, y) {
        const item = drag.item;
        const rect = item.getBoundingClientRect();
        drag.started = true;
        drag.offsetX = x - rect.left;
        drag.offsetY = y - rect.top;
        drag.origin = {parent: item.parentNode, next: item.nextSibling};

        // Le « fantôme » : une copie de la carte qui suit le pointeur. Pas d'ombre
        // (règle du kit) : un contour Piment montre la carte « en main ».
        const ghost = item.cloneNode(true);
        ghost.removeAttribute('data-at-drag');
        Object.assign(ghost.style, {
            position: 'fixed', zIndex: 1000, pointerEvents: 'none', margin: 0,
            width: rect.width + 'px', left: rect.left + 'px', top: rect.top + 'px',
            transform: 'rotate(2deg)', outline: '2px solid var(--piment)', outlineOffset: '2px',
        });
        document.body.appendChild(ghost);
        drag.ghost = ghost;

        item.classList.add('at-card--dragging');
        document.body.style.userSelect = 'none';
        if (navigator.vibrate && drag.pointerType !== 'mouse') { navigator.vibrate(15); }
    }

    function moveGhost(x, y) {
        drag.ghost.style.left = (x - drag.offsetX) + 'px';
        drag.ghost.style.top = (y - drag.offsetY) + 'px';
    }

    /** Place la vraie carte (qui sert de repère) là où elle serait déposée. */
    function updateDropTarget(x, y) {
        const under = document.elementFromPoint(x, y);
        const zone = under ? under.closest('[data-at-drop]') : null;
        document.querySelectorAll('.at-col--over').forEach((el) => el !== zone && el.classList.remove('at-col--over'));
        if (!zone) {
            drag.zone = null;
            return;
        }
        zone.classList.add('at-col--over');
        drag.zone = zone;

        const list = zoneList(zone);
        const siblings = cardsOf(zone).filter((el) => el !== drag.item);
        const before = siblings.find((el) => {
            const r = el.getBoundingClientRect();
            return y < r.top + r.height / 2;
        });
        if (before) {
            if (before.previousSibling !== drag.item) { list.insertBefore(drag.item, before); }
        } else if (list.lastElementChild !== drag.item) {
            list.appendChild(drag.item);
        }
    }

    /** Défilement automatique près des bords de l'écran. */
    function autoScroll(y) {
        if (y < 60) { window.scrollBy(0, -14); }
        if (y > window.innerHeight - 60) { window.scrollBy(0, 14); }
    }

    function revert(current) {
        const {parent, next} = current.origin;
        parent.insertBefore(current.item, next && next.parentNode === parent ? next : null);
    }

    function endDrag(commit) {
        const current = drag;
        drag = null;
        clearTimeout(current.timer);
        document.body.style.userSelect = '';
        document.querySelectorAll('.at-col--over').forEach((el) => el.classList.remove('at-col--over'));
        if (!current.started) { return; }

        current.ghost.remove();
        current.item.classList.remove('at-card--dragging');

        // Empêche le « clic » qui suit le relâchement d'ouvrir la fiche.
        const swallow = (e) => { e.preventDefault(); e.stopPropagation(); };
        document.addEventListener('click', swallow, {capture: true, once: true});
        setTimeout(() => document.removeEventListener('click', swallow, {capture: true}), 50);

        if (!commit || !current.zone) {
            revert(current);
            updateCounts();
            return;
        }
        commitMove(current);
    }

    async function commitMove(current) {
        const zone = current.zone;
        const item = current.item;
        const sameZone = current.sourceZone === zone;
        const orderedIds = cardsOf(zone).map((el) => Number(el.dataset.applicationId));

        // Rien n'a bougé (lâchée à sa place d'origine) : pas d'appel au serveur.
        if (sameZone && current.origin.next === item.nextSibling) { return; }

        updateCounts();
        const result = await requestJson(item.dataset.moveUrl, {stage: zone.dataset.stage, orderedIds: orderedIds});
        if (!result.ok) {
            revert(current);
            updateCounts();
            toast(result.error || 'Déplacement impossible.', true);
            return;
        }

        // La pastille d'échéance n'a pas de sens pour une candidature close (et
        // inversement) : si la carte change de « famille », on recharge la page
        // pour afficher la carte telle que le serveur la dessine.
        const closedStages = ['accepted', 'rejected', 'abandoned'];
        const wasClosed = current.sourceZone && closedStages.includes(current.sourceZone.dataset.stage);
        const isClosed = closedStages.includes(zone.dataset.stage);
        if (wasClosed !== isClosed) {
            location.reload();
            return;
        }
        if (!sameZone) {
            toast('Étape : ' + result.stageLabel);
        }
    }

    document.addEventListener('pointerdown', (event) => {
        const item = event.target.closest('[data-at-drag]');
        if (!item || event.button !== 0 || drag) { return; }
        if (event.target.closest('button, input, select, textarea, form')) { return; }
        // Souris : pas de sélection de texte ni de « glisser de lien » natif.
        if (event.pointerType === 'mouse') { event.preventDefault(); }

        drag = {
            item: item,
            pointerId: event.pointerId,
            pointerType: event.pointerType,
            startX: event.clientX,
            startY: event.clientY,
            started: false,
            sourceZone: item.closest('[data-at-drop]'),
            zone: null,
        };
        if (event.pointerType !== 'mouse') {
            const x = event.clientX;
            const y = event.clientY;
            drag.timer = setTimeout(() => {
                if (drag && !drag.started) {
                    startDrag(x, y);
                    updateDropTarget(x, y);
                }
            }, LONG_PRESS_MS);
        }
    });

    // Neutralise le glisser natif des liens et la sélection au clic-glissé sur les cartes.
    document.addEventListener('dragstart', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-at-drag]')) { event.preventDefault(); }
    });

    document.addEventListener('pointermove', (event) => {
        if (!drag || event.pointerId !== drag.pointerId) { return; }
        const distance = Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY);
        if (!drag.started) {
            if (drag.pointerType === 'mouse' && distance > DRAG_THRESHOLD) {
                startDrag(event.clientX, event.clientY);
            } else {
                // Au doigt, bouger AVANT la fin de l'appui long = faire défiler la page.
                if (drag.pointerType !== 'mouse' && distance > 10) {
                    clearTimeout(drag.timer);
                    drag = null;
                }
                return;
            }
        }
        event.preventDefault();
        moveGhost(event.clientX, event.clientY);
        updateDropTarget(event.clientX, event.clientY);
        autoScroll(event.clientY);
    }, {passive: false});

    document.addEventListener('pointerup', (event) => {
        if (drag && event.pointerId === drag.pointerId) { endDrag(true); }
    });
    document.addEventListener('pointercancel', (event) => {
        if (drag && event.pointerId === drag.pointerId) { endDrag(false); }
    });
    // Pendant un glisser au doigt : pas de défilement ni de menu contextuel.
    document.addEventListener('touchmove', (event) => {
        if (drag && drag.started) { event.preventDefault(); }
    }, {passive: false});
    document.addEventListener('contextmenu', (event) => {
        if (drag) { event.preventDefault(); }
    });
    // Échap annule le glisser en cours.
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && drag) { endDrag(false); }
    });

    // ═══════════════════════════════════════════════════════════════════════
    // 3. Menu « Étape » de la liste mobile
    // ═══════════════════════════════════════════════════════════════════════
    // Changer d'étape envoie le formulaire tout de suite (le bouton « OK », utile
    // sans JavaScript, est masqué par le CSS quand <html> a la classe « js »).

    document.querySelectorAll('select[data-at-autosubmit]').forEach((select) => {
        select.addEventListener('change', () => {
            select.disabled = false;
            select.form.requestSubmit ? select.form.requestSubmit() : select.form.submit();
        });
    });

    // ═══════════════════════════════════════════════════════════════════════
    // 4. Notes enregistrées automatiquement
    // ═══════════════════════════════════════════════════════════════════════
    // On enregistre 1,2 s après la dernière frappe (« debounce »), et aussi quand
    // le champ perd le focus ou que la page se ferme. Un seul envoi à la fois : si
    // l'artiste écrit pendant un envoi, on renvoie la dernière version ensuite.

    const notesForm = document.querySelector('form[data-at-notes]');
    if (notesForm) {
        const textarea = notesForm.querySelector('textarea');
        const status = notesForm.querySelector('[data-at-notes-status]');
        const url = notesForm.dataset.url;
        const DEBOUNCE_MS = 1200;
        let lastSaved = textarea.value;
        let timer = null;
        let saving = false;
        let pending = false;

        function setStatus(text, isError = false) {
            status.textContent = text;
            status.classList.toggle('at-notes-status--error', isError);
        }

        async function save() {
            clearTimeout(timer);
            const value = textarea.value;
            if (value === lastSaved) { return; }
            if (saving) { pending = true; return; }

            saving = true;
            setStatus('Enregistrement…');
            const result = await requestJson(url, {notes: value});
            saving = false;

            if (result.ok) {
                lastSaved = value;
                setStatus('Enregistré à ' + result.savedAt);
            } else {
                setStatus(result.error || 'Pas enregistré. Réessaie dans un instant.', true);
            }
            if (pending) {
                pending = false;
                save();
            }
        }

        textarea.addEventListener('input', () => {
            setStatus('Modifications non enregistrées');
            clearTimeout(timer);
            timer = setTimeout(save, DEBOUNCE_MS);
        });
        textarea.addEventListener('blur', save);

        // Fermeture de l'onglet : on tente un dernier envoi (keepalive permet à la
        // requête de partir même si la page se ferme). Les navigateurs refusent un
        // corps keepalive de plus de 64 Ko : au-delà, on n'essaie pas (l'envoi au
        // « blur » et celui 1,2 s après la frappe restent le filet principal).
        const KEEPALIVE_MAX_BYTES = 60000;
        window.addEventListener('pagehide', () => {
            if (textarea.value === lastSaved) { return; }
            const body = JSON.stringify({notes: textarea.value});
            if (new Blob([body]).size >= KEEPALIVE_MAX_BYTES) { return; }
            fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body,
            }).catch(() => { /* la page se ferme : plus personne à prévenir */ });
        });

        // L'envoi classique du formulaire (sans JS) reste possible ; avec JS on
        // l'intercepte pour enregistrer sans recharger la page.
        notesForm.addEventListener('submit', (event) => {
            event.preventDefault();
            save();
        });
    }
}());
