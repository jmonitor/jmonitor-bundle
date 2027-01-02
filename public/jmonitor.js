(function () {
    'use strict';

    var STORAGE_KEY = 'jmonitor.live';
    var FOLD_KEY = 'jmonitor.';
    var AVATARS_KEY = 'jmonitor.avatars';
    var USERS_KEY = 'jmonitor.users';
    var SORTS_KEY = 'jmonitor.sorts';
    var WIDTH_KEY = 'jmonitor.width';
    var WIDE_ROOM = '(min-width: 1728px)';
    var GLIDE = 700;
    var SORT = /^[a-z0-9]+\.(asc|desc)$/;
    var SCROLLERS = '.jm-table-wrap[id], .jm-digest__scroll[id]';
    var GRAVATAR = 'https://gravatar.com/avatar/';
    var INTERVAL = 10000;
    var LATE = 60000;
    var TIMEOUT = 300000;
    var TV_WIDTH = 1920;
    var TV_HEIGHT = 1080;
    var TV_IDLE = 2000;
    var FAST_DELAY = 2000;
    var FAST_TRIES = 5;
    var SECOND = 1000;
    var PAGE_PARAMETERS = ['period', 'sort', 'dir'];
    var ROWS = '.jm-instances__row';
    var PINS_COOKIE = 'jmonitor_tabs';
    var PIN = /^[a-z][a-z-]*$/;
    var NARROW = '(max-width: 720px)';
    var root = document.querySelector('[data-jm-live]');
    var glides = 0;

    revealCurrentInstances(document);
    revealCurrentTab();
    restoreFolds(document);
    var missingPhotos = {};
    var photos = readAvatars() === 'gravatar';
    var usersTable = readUsers() === 'table';
    showUsers();
    showAvatars(document);
    showTimes(document);
    offerPreferences();
    offerWidth();

    function offerWidth() {
        var rail = document.querySelector('[data-jm-wide]');
        if (!rail) {
            return;
        }

        var wide = false;
        try {
            wide = window.localStorage.getItem(WIDTH_KEY) === 'wide';
        } catch (e) {
            // storage blocked: the page opens at its usual width
        }

        var room = window.matchMedia(WIDE_ROOM);
        function follow() {
            rail.hidden = !room.matches;
            showWidth(rail, wide && room.matches);
        }

        follow();
        room.addEventListener('change', follow);
        rail.querySelector('[data-jm-wide-toggle]').addEventListener('click', function () {
            wide = !wide;
            try {
                window.localStorage.setItem(WIDTH_KEY, wide ? 'wide' : 'usual');
            } catch (e) {
                // storage blocked: the width lasts until the page is left
            }
            glide(function () {
                showWidth(rail, wide);
            });
        });
    }

    function showWidth(rail, wide) {
        var button = rail.querySelector('[data-jm-wide-toggle]');
        var label = wide ? 'Collapse' : 'Expand';

        if (wide) {
            document.body.setAttribute('data-jm-width', 'wide');
        } else {
            document.body.removeAttribute('data-jm-width');
        }
        button.setAttribute('aria-label', label + ' the page');
        button.setAttribute('aria-expanded', String(wide));
        button.querySelector('[data-jm-wide-label]').textContent = label;
    }

    function glide(change) {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            change();

            return;
        }

        var page = document.documentElement;
        var pills = Array.from(document.querySelectorAll('.jm-pills__item'));
        var places = pills.map(placeOf);
        var glided = ++glides;
        var end = performance.now() + GLIDE;

        page.classList.add('jm-gliding');
        // the columns close from the width this layout gives them
        page.getBoundingClientRect();
        change();

        window.requestAnimationFrame(function follow(now) {
            if (glided !== glides) {
                return;
            }

            pills.forEach(function (pill, index) {
                var place = placeOf(pill);
                var from = places[index];
                places[index] = place;
                if (place.top !== from.top || Math.abs(place.left - from.left) > 1) {
                    pill.animate([{ translate: (from.left - place.left) + 'px ' + (from.top - place.top) + 'px' }, { translate: '0 0' }], { duration: 250, easing: 'ease-out' });
                }
            });

            if (now < end) {
                window.requestAnimationFrame(follow);
            } else {
                page.classList.remove('jm-gliding');
            }
        });
    }

    function placeOf(pill) {
        return { left: pill.offsetLeft - pill.parentNode.offsetLeft, top: pill.offsetTop - pill.parentNode.offsetTop };
    }

    function readAvatars() {
        try {
            return window.localStorage.getItem(AVATARS_KEY);
        } catch (e) {
            return null;
        }
    }

    function readUsers() {
        try {
            return window.localStorage.getItem(USERS_KEY);
        } catch (e) {
            return null;
        }
    }

    function showUsers() {
        if (!root) {
            return;
        }

        if (usersTable) {
            root.setAttribute('data-jm-users', 'table');
        } else {
            root.removeAttribute('data-jm-users');
        }
    }

    function offerPreferences() {
        var card = document.querySelector('[data-jm-fold="preferences"]');
        if (!card) {
            return;
        }

        var choices = card.querySelectorAll('[data-jm-avatars], [data-jm-users-as]');
        for (var i = 0; i < choices.length; i++) {
            choices[i].checked = choices[i].value === (choices[i].hasAttribute('data-jm-avatars') ? (photos ? 'gravatar' : 'initials') : (usersTable ? 'table' : 'avatars'));
        }
        card.hidden = false;
    }

    document.addEventListener('change', function (event) {
        var choice = event.target;
        if (!choice.matches || !choice.matches('[data-jm-avatars], [data-jm-users-as]') || !choice.checked) {
            return;
        }

        var users = choice.hasAttribute('data-jm-users-as');
        if (users) {
            usersTable = choice.value === 'table';
        } else {
            photos = choice.value === 'gravatar';
        }

        try {
            window.localStorage.setItem(users ? USERS_KEY : AVATARS_KEY, choice.value);
        } catch (e) {
            // storage blocked: the choice lasts until the page is left
        }

        showUsers();
        showAvatars(document);
    });

    function showAvatars(scope) {
        var avatars = scope.querySelectorAll('[data-jm-gravatar]');

        for (var i = 0; i < avatars.length; i++) {
            var avatar = avatars[i];
            var hash = avatar.getAttribute('data-jm-gravatar');
            var photo = avatar.querySelector('img');

            if (!photos || missingPhotos[hash]) {
                if (photo) {
                    avatar.removeChild(photo);
                }

                continue;
            }

            if (photo) {
                continue;
            }

            var far = avatar.closest('.jm-face') !== null;
            var size = far ? 152 : 44;

            photo = document.createElement('img');
            photo.className = 'jm-avatar__photo';
            photo.alt = '';
            photo.width = size;
            photo.height = size;
            photo.loading = far ? 'lazy' : 'eager';
            photo.referrerPolicy = 'no-referrer';
            photo.addEventListener('error', forgetPhoto);
            photo.src = GRAVATAR + encodeURIComponent(hash) + '?s=' + size + '&d=404';
            avatar.appendChild(photo);
        }
    }

    function showTimes(scope) {
        var times = scope.querySelectorAll('[data-jm-at]');

        for (var i = 0; i < times.length; i++) {
            var date = new Date(parseInt(times[i].getAttribute('data-jm-at'), 10) * SECOND);
            var days = (date - Date.now()) / (24 * 3600 * SECOND);
            var day = Math.abs(days) < 1 ? '' : date.toLocaleDateString([], Math.abs(days) < 6 ? { weekday: 'short' } : { day: 'numeric', month: 'short' });
            var hour = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

            times[i].textContent = (day ? unbroken(day) + ' ' : '') + unbroken(hour);
            times[i].hidden = false;
        }
    }

    function unbroken(text) {
        return text.replace(/ /g, '\u00a0');
    }

    function forgetPhoto(event) {
        var photo = event.target;
        var avatar = photo.parentNode;

        if (avatar) {
            missingPhotos[avatar.getAttribute('data-jm-gravatar')] = true;
            avatar.removeChild(photo);
        }
    }

    function restoreFolds(scope) {
        var cards = scope.querySelectorAll('details[data-jm-fold]');

        for (var i = 0; i < cards.length; i++) {
            var state = null;
            try {
                state = window.localStorage.getItem(FOLD_KEY + cards[i].getAttribute('data-jm-fold'));
            } catch (e) {
                // storage blocked: the card stays as it came
            }

            if (state) {
                cards[i].open = state === 'open';
            }
        }
    }

    document.addEventListener('toggle', function (event) {
        var card = event.target;
        if (!card.matches || !card.matches('details[data-jm-fold]')) {
            return;
        }

        try {
            window.localStorage.setItem(FOLD_KEY + card.getAttribute('data-jm-fold'), card.open ? 'open' : 'closed');
        } catch (e) {
            // storage blocked: the card comes back as it was on the next page
        }
    }, true);

    function isOpen(popover) {
        try {
            return popover.matches(':popover-open');
        } catch (e) {
            return false;
        }
    }

    function placeAlerts(list) {
        var toggler = document.querySelector('[popovertarget="' + list.id + '"]');

        if (!toggler) {
            return;
        }

        var rect = toggler.getBoundingClientRect();
        var width = document.documentElement.clientWidth;
        var scale = Math.max(1, parseFloat(window.getComputedStyle(list).getPropertyValue('--jm-tv-zoom')) || 1);
        var listWidth = Math.min(400 * scale, width - 32);

        list.parentNode.style.setProperty('--jm-raised-top', Math.round(rect.bottom + 8) + 'px');
        list.parentNode.style.setProperty('--jm-raised-left', Math.round(Math.max(16, Math.min(rect.left, width - 16 - listWidth))) + 'px');
    }

    function placeOpenAlerts() {
        var list = document.querySelector('[data-jm-raised]');

        if (list && isOpen(list)) {
            placeAlerts(list);
        }
    }

    document.addEventListener('beforetoggle', function (event) {
        if (event.target.matches && event.target.matches('[data-jm-raised]')) {
            if (event.newState === 'open') {
                placeAlerts(event.target);
            }

            event.target.parentNode.toggleAttribute('data-jm-open', event.newState === 'open');
        }
    }, true);

    window.addEventListener('resize', placeOpenAlerts);
    window.addEventListener('scroll', placeOpenAlerts, { capture: true, passive: true });

    function togglerOf(menu) {
        return document.querySelector('[popovertarget="' + menu.id + '"]');
    }

    function placeSorts() {
        var menu = openSorts();
        var toggler = menu && togglerOf(menu);

        if (!toggler) {
            return;
        }

        var rect = toggler.getBoundingClientRect();
        var page = document.documentElement;
        var top = rect.bottom + 4;

        if (top + menu.offsetHeight > page.clientHeight - 8 && rect.top - 4 - menu.offsetHeight >= 8) {
            top = rect.top - 4 - menu.offsetHeight;
        }

        menu.style.left = Math.round(window.scrollX + Math.max(8, Math.min(rect.left, page.clientWidth - 8 - menu.offsetWidth))) + 'px';
        menu.style.top = Math.round(window.scrollY + top) + 'px';
    }

    function openSorts() {
        var menus = document.querySelectorAll('[data-jm-sorts]');

        for (var i = 0; i < menus.length; i++) {
            if (isOpen(menus[i])) {
                return menus[i];
            }
        }

        return null;
    }

    function reopenSorts(id, focused) {
        var menu = id ? document.getElementById(id) : null;
        var toggler = menu && togglerOf(menu);

        if (!toggler) {
            return;
        }

        // the popover gives the focus back, once closed, to what held it when it opened
        if (focused) {
            toggler.focus({ preventScroll: true });
        }

        menu.showPopover();
        placeSorts();
    }

    document.addEventListener('beforetoggle', function (event) {
        if (event.newState === 'open' && event.target.matches && event.target.matches('[data-jm-sorts]')) {
            window.requestAnimationFrame(placeSorts);
        }
    }, true);

    window.addEventListener('resize', placeSorts);

    function readPins() {
        var cookies = document.cookie.split('; ');

        for (var i = 0; i < cookies.length; i++) {
            if (cookies[i].indexOf(PINS_COOKIE + '=') === 0) {
                return cookies[i].slice(PINS_COOKIE.length + 1).split('.').filter(function (id) {
                    return PIN.test(id);
                });
            }
        }

        return [];
    }

    function writePins(pins) {
        document.cookie = PINS_COOKIE + '=' + pins.join('.') + '; path=/; max-age=31536000; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
    }

    function showPins() {
        var pins = readPins();
        var tabs = document.querySelectorAll('[data-jm-pinnable]');
        var buttons = document.querySelectorAll('[data-jm-pin]');

        for (var t = 0; t < tabs.length; t++) {
            tabs[t].hidden = pins.indexOf(tabs[t].getAttribute('data-jm-pinnable')) < 0 && !tabs[t].querySelector('[aria-current]');
        }

        orderTabs(pins);

        for (var b = 0; b < buttons.length; b++) {
            var pinned = pins.indexOf(buttons[b].getAttribute('data-jm-pin')) >= 0;
            var on = buttons[b].querySelector('[data-jm-pinned]');
            var off = buttons[b].querySelector('[data-jm-unpinned]');

            if (buttons[b].hasAttribute('aria-checked')) {
                buttons[b].setAttribute('aria-checked', pinned ? 'true' : 'false');
            }

            if (on && off) {
                on.hidden = !pinned;
                off.hidden = pinned;
            }
        }
    }

    // a tab already in its place is not moved: a move takes its focus
    function orderTabs(pins) {
        var rows = document.querySelectorAll('.jm-tabs__row');

        for (var r = 0; r < rows.length; r++) {
            var list = rows[r].querySelector('.jm-tabs__list');
            var switches = rows[r].querySelectorAll('[data-jm-pin]');
            var ids = [];
            var next = list ? list.querySelector('[data-jm-pinnable]') : null;

            for (var p = 0; p < pins.length; p++) {
                if (ids.indexOf(pins[p]) < 0) {
                    ids.push(pins[p]);
                }
            }

            for (var s = 0; s < switches.length; s++) {
                if (ids.indexOf(switches[s].getAttribute('data-jm-pin')) < 0) {
                    ids.push(switches[s].getAttribute('data-jm-pin'));
                }
            }

            for (var i = 0; list && i < ids.length; i++) {
                var tab = list.querySelector('[data-jm-pinnable="' + ids[i] + '"]');

                if (tab === null) {
                    continue;
                }

                if (tab === next) {
                    next = next.nextElementSibling;
                } else {
                    list.insertBefore(tab, next);
                }
            }
        }
    }

    function revealTab(id) {
        var tab = document.querySelector('.jm-tabs__list [data-jm-pinnable="' + id + '"]');
        var list = tab ? tab.parentNode : null;
        var over = list ? tab.getBoundingClientRect().right - list.getBoundingClientRect().right : 0;

        if (over > 0) {
            list.scrollLeft += over;
        }
    }

    function isShownAsTab(id) {
        var tabs = document.querySelectorAll('[data-jm-pinnable]');

        for (var i = 0; i < tabs.length; i++) {
            if (tabs[i].getAttribute('data-jm-pinnable') === id) {
                return tabs[i].querySelector('[aria-current]') !== null;
            }
        }

        return false;
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-jm-pin]') : null;
        var id = button ? button.getAttribute('data-jm-pin') : '';

        if (!PIN.test(id)) {
            return;
        }

        var pins = readPins();
        var at = pins.indexOf(id);
        var overview = document.getElementById('jm-tab-overview');

        if (at < 0) {
            pins.push(id);
        } else {
            pins.splice(at, 1);
        }

        writePins(pins);

        if (at >= 0 && overview && isShownAsTab(id) && readPins().indexOf(id) < 0) {
            window.location.assign(overview.href);

            return;
        }

        showPins();

        if (at < 0) {
            revealTab(id);
        }
    });

    // a browser may keep a cookie a script wrote for a week only: each visit renews it
    if (readPins().length > 0) {
        writePins(readPins());
    }

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            showPins();
        }
    });

    function placeTabsMenu() {
        var menu = document.querySelector('[data-jm-tabs-menu]');
        var toggler = menu && isOpen(menu) ? togglerOf(menu) : null;
        var row = toggler ? toggler.closest('.jm-tabs__row') : null;

        if (!row) {
            return;
        }

        var rect = toggler.getBoundingClientRect();

        // pinning moves the button along the row: the open menu stays under the pointer
        if (!menu.style.left) {
            var page = document.documentElement;
            var left = rect.left;

            menu.style.width = '';

            if (window.matchMedia(NARROW).matches) {
                left = row.getBoundingClientRect().left;
                menu.style.width = row.offsetWidth + 'px';
            }

            menu.style.left = Math.round(window.scrollX + Math.max(8, Math.min(left, page.clientWidth - 8 - menu.offsetWidth))) + 'px';
        }

        menu.style.top = Math.round(window.scrollY + rect.bottom + 8) + 'px';
    }

    document.addEventListener('beforetoggle', function (event) {
        var menu = event.target.matches && event.target.matches('[data-jm-tabs-menu]') ? event.target : null;

        if (!menu) {
            return;
        }

        if (event.newState === 'open') {
            window.requestAnimationFrame(placeTabsMenu);
        } else {
            menu.style.cssText = '';
        }
    }, true);

    window.addEventListener('resize', function () {
        var menu = document.querySelector('[data-jm-tabs-menu]');

        if (menu) {
            menu.style.left = '';
        }

        placeTabsMenu();
    });

    var tipOpener = null;

    function tipOf(opener) {
        var tip = document.getElementById(opener.id + '-tip');

        return tip && tip.showPopover ? tip : null;
    }

    function placeTip() {
        var tip = tipOpener && tipOf(tipOpener);

        if (!tip || !isOpen(tip)) {
            return;
        }

        var rect = tipOpener.getBoundingClientRect();
        var width = document.documentElement.clientWidth;
        var height = document.documentElement.clientHeight;
        var top = rect.bottom + 6;

        if (top + tip.offsetHeight > height - 8 && rect.top - 6 - tip.offsetHeight >= 8) {
            top = rect.top - 6 - tip.offsetHeight;
        }

        tip.style.left = Math.round(Math.max(8, Math.min(rect.left, width - 8 - tip.offsetWidth))) + 'px';
        tip.style.top = Math.round(top) + 'px';
    }

    var tipHiding = null;

    function keepTip() {
        window.clearTimeout(tipHiding);
        tipHiding = null;
    }

    function hideTip() {
        var tip = tipOpener && tipOf(tipOpener);

        keepTip();
        tipOpener = null;

        if (tip && isOpen(tip)) {
            tip.hidePopover();
        }
    }

    function showTip(opener) {
        var tip = tipOf(opener);

        if (!tip) {
            return;
        }

        if (tipOpener !== opener) {
            hideTip();
        }

        keepTip();

        if (!isOpen(tip)) {
            tip.showPopover();
        }

        tipOpener = opener;
        placeTip();
    }

    function reopenTip(id) {
        var opener = id ? document.getElementById(id) : null;

        tipOpener = null;

        if (opener) {
            showTip(opener);
        }
    }

    function tipOpenerOf(target) {
        return target && target.closest ? target.closest('[data-jm-tip]') : null;
    }

    function inTip(node) {
        var tip = tipOpener && tipOf(tipOpener);

        return !!node && !!tipOpener && (tipOpener.contains(node) || (!!tip && tip.contains(node)));
    }

    function tipHovered() {
        var tip = tipOpener && tipOf(tipOpener);

        return !!tipOpener && (tipOpener.matches(':hover') || (!!tip && tip.matches(':hover')));
    }

    document.addEventListener('pointerover', function (event) {
        if (event.pointerType !== 'mouse') {
            return;
        }

        var opener = tipOpenerOf(event.target);

        if (opener) {
            showTip(opener);
        } else if (inTip(event.target)) {
            keepTip();
        }
    });

    document.addEventListener('pointerout', function (event) {
        if (event.pointerType === 'mouse' && inTip(event.target) && !inTip(event.relatedTarget) && !tipOpener.matches(':focus-visible')) {
            keepTip();
            tipHiding = window.setTimeout(hideTip, 200);
        }
    });

    document.addEventListener('focusin', function (event) {
        var opener = tipOpenerOf(event.target);

        if (opener && opener.matches(':focus-visible')) {
            showTip(opener);
        }
    });

    document.addEventListener('focusout', function (event) {
        if (tipOpener && event.target === tipOpener && !tipHovered()) {
            hideTip();
        }
    });

    document.addEventListener('click', function (event) {
        var opener = tipOpenerOf(event.target);

        if (opener) {
            showTip(opener);
        }
    });

    document.addEventListener('pointerdown', function (event) {
        if (tipOpener && !inTip(event.target)) {
            hideTip();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && tipOpener) {
            hideTip();
        }
    });

    window.addEventListener('resize', placeTip);
    window.addEventListener('scroll', placeTip, { capture: true, passive: true });

    var CURVE = '.jm-curve[data-jm-curve-points]';
    var CURVE_SNAP = 12;
    var curve = null;
    var curveMarks = [];
    var curveTitled = null;
    var curvePointer = null;

    function curveOf(target) {
        return target && target.closest ? target.closest(CURVE) : null;
    }

    function curvePoints(element) {
        try {
            var points = JSON.parse(element.getAttribute('data-jm-curve-points'));

            return Array.isArray(points) ? points : [];
        } catch (e) {
            return [];
        }
    }

    function nearestPoint(points, position, reach) {
        var index = Math.max(0, Math.min(points.length - 1, Math.round(position)));

        for (var distance = 0; distance <= reach; distance++) {
            if (points[index - distance]) {
                return index - distance;
            }

            if (points[index + distance]) {
                return index + distance;
            }
        }

        return -1;
    }

    function curveTime(seconds) {
        var date = new Date(seconds * SECOND);
        var time = date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

        return date.toDateString() === new Date().toDateString() ? time : date.toLocaleDateString([], { day: 'numeric', month: 'short' }) + ' ' + time;
    }

    function curvePart(tag, className) {
        var element = document.createElement(tag);
        element.className = className;
        element.setAttribute('aria-hidden', 'true');

        return element;
    }

    function holdTitle(element) {
        var titled = element.closest('[title]');

        if (titled) {
            titled.setAttribute('data-jm-title', titled.getAttribute('title'));
            titled.removeAttribute('title');
            curveTitled = titled;
        }
    }

    function giveTitleBack() {
        if (curveTitled) {
            curveTitled.setAttribute('title', curveTitled.getAttribute('data-jm-title'));
            curveTitled.removeAttribute('data-jm-title');
            curveTitled = null;
        }
    }

    function hideCurveMark(mark) {
        if (isOpen(mark.tip)) {
            mark.tip.hidePopover();
        }

        mark.tip.hidden = true;
        mark.dot.remove();
        mark.guide.remove();
    }

    function hideCurvePoint() {
        curveMarks.forEach(hideCurveMark);
    }

    function leaveCurve() {
        hideCurvePoint();
        giveTitleBack();
        curve = null;
    }

    function curveMark(rank) {
        if (!curveMarks[rank]) {
            var tip = curvePart('div', 'jm-tip jm-curve-tip');
            tip.setAttribute('popover', 'manual');
            tip.appendChild(curvePart('span', 'jm-curve-tip__time'));
            tip.appendChild(curvePart('span', 'jm-curve-tip__value'));
            tip.appendChild(curvePart('span', 'jm-curve-tip__server'));
            curveMarks[rank] = { tip: tip, dot: curvePart('span', 'jm-curve__dot'), guide: curvePart('span', 'jm-curve__guide') };
        }

        return curveMarks[rank];
    }

    function curveSpacing(svg, points) {
        var width = svg.getBoundingClientRect().width;

        return points.length > 1 ? width / (points.length - 1) : width;
    }

    function curveStart(element, index, count) {
        return parseInt(element.getAttribute('data-jm-curve-last'), 10) - (count - 1 - index) * parseInt(element.getAttribute('data-jm-curve-step'), 10);
    }

    function isInView(element) {
        var box = element.getBoundingClientRect();
        var header = document.querySelector('body.jm .jm-header');

        return box.bottom > (header ? Math.max(0, header.getBoundingClientRect().bottom) : 0) && box.top < document.documentElement.clientHeight;
    }

    function markCurvePoint(mark, element, points, index) {
        var svg = element.querySelector('svg');
        var box = svg.getBoundingClientRect();
        var style = window.getComputedStyle(svg);
        var top = parseFloat(style.paddingTop) || 0;
        var inner = box.height - top - (parseFloat(style.paddingBottom) || 0);
        var x = box.left + (points.length > 1 ? index * curveSpacing(svg, points) : 0);
        var y = box.top + top + points[index][0] / svg.viewBox.baseVal.height * inner;
        var frame = element.getBoundingClientRect();
        var tip = mark.tip;

        mark.guide.style.left = (x - frame.left) + 'px';
        mark.dot.style.left = (x - frame.left) + 'px';
        mark.dot.style.top = (y - frame.top) + 'px';
        element.appendChild(mark.guide);
        element.appendChild(mark.dot);

        var host = element.closest('.jm') || document.body;
        if (tip.parentNode !== host) {
            host.appendChild(tip);
        }

        tip.firstChild.textContent = curveTime(curveStart(element, index, points.length));
        tip.children[1].textContent = points[index][1];
        tip.lastChild.textContent = points[index][2] || '';
        mark.dot.classList.toggle('jm-curve__dot--other', Boolean(points[index][2]));
        tip.hidden = false;

        if (tip.showPopover && !isOpen(tip)) {
            tip.showPopover();
        }

        var width = document.documentElement.clientWidth;
        var below = box.bottom + 6;

        tip.style.left = Math.round(Math.max(8, Math.min(x - tip.offsetWidth / 2, width - 8 - tip.offsetWidth))) + 'px';
        tip.style.top = Math.round(below + tip.offsetHeight <= document.documentElement.clientHeight - 8 ? below : box.top - 6 - tip.offsetHeight) + 'px';
    }

    function showCurvePoint(element, clientX) {
        var svg = element.querySelector('svg');
        var points = curvePoints(element);

        if (element !== curve) {
            leaveCurve();
            curve = element;
            holdTitle(element);
        }

        if (!svg || points.length === 0) {
            hideCurvePoint();

            return;
        }

        var spacing = curveSpacing(svg, points);
        var index = nearestPoint(points, points.length > 1 ? (clientX - svg.getBoundingClientRect().left) / spacing : 0, Math.ceil(CURVE_SNAP / Math.max(1, spacing)));

        if (index < 0) {
            hideCurvePoint();

            return;
        }

        var group = element.closest('[data-jm-content]');
        var others = group ? group.querySelectorAll(CURVE) : [];
        var start = curveStart(element, index, points.length);
        var marked = 1;

        markCurvePoint(curveMark(0), element, points, index);

        for (var i = 0; i < others.length; i++) {
            var otherPoints = others[i] === element ? [] : curvePoints(others[i]);

            if (otherPoints[index] && isInView(others[i]) && curveStart(others[i], index, otherPoints.length) === start) {
                markCurvePoint(curveMark(marked++), others[i], otherPoints, index);
            }
        }

        curveMarks.slice(marked).forEach(hideCurveMark);
    }

    function followCurve() {
        if (!curve || curve.isConnected) {
            return;
        }

        var target = curvePointer ? document.elementFromPoint(curvePointer.x, curvePointer.y) : null;
        var element = curveOf(target);

        curveTitled = null;
        curve = null;

        if (element) {
            showCurvePoint(element, curvePointer.x);
        } else {
            leaveCurve();
        }
    }

    document.addEventListener('pointermove', function (event) {
        var element = curveOf(event.target);

        if (element) {
            curvePointer = { x: event.clientX, y: event.clientY };
            showCurvePoint(element, event.clientX);
        } else if (curve) {
            leaveCurve();
        }
    }, { passive: true });

    document.addEventListener('pointerdown', function (event) {
        var element = curveOf(event.target);

        if (element) {
            curvePointer = { x: event.clientX, y: event.clientY };
            showCurvePoint(element, event.clientX);
        } else if (curve) {
            leaveCurve();
        }
    });

    document.addEventListener('pointerout', function (event) {
        if (event.pointerType === 'mouse' && curve && !curve.contains(event.relatedTarget)) {
            leaveCurve();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && curve) {
            leaveCurve();
        }
    });

    window.addEventListener('scroll', function () {
        if (curve) {
            leaveCurve();
        }
    }, { capture: true, passive: true });

    function revealCurrentInstances(scope) {
        var rows = scope.querySelectorAll('.jm-instances__row');
        for (var r = 0; r < rows.length; r++) {
            reveal(rows[r], rows[r].querySelector('[aria-current="true"]'));
        }
    }

    function revealCurrentTab() {
        var list = document.querySelector('.jm-tabs__list');

        if (list) {
            reveal(list, list.querySelector('[aria-current="page"]'));
        }
    }

    function reveal(nav, current) {
        if (current && nav.scrollWidth > nav.clientWidth) {
            nav.scrollLeft += current.getBoundingClientRect().left - nav.getBoundingClientRect().left - (nav.clientWidth - current.offsetWidth) / 2;
        }
    }

    function selectTab(tab) {
        var list = tab.closest('[role="tablist"]');
        var tabs = list ? list.querySelectorAll('[role="tab"]') : [tab];

        for (var t = 0; t < tabs.length; t++) {
            var selected = tabs[t] === tab;
            var pane = document.getElementById(tabs[t].getAttribute('aria-controls'));
            tabs[t].setAttribute('aria-selected', selected ? 'true' : 'false');
            tabs[t].tabIndex = selected ? 0 : -1;

            if (pane) {
                pane.hidden = !selected;
            }
        }
    }

    function scrollTabsToTop(tab) {
        var card = tab.closest('.jm-dcard');
        var body = card ? card.querySelector('.jm-dcard__body') : null;

        if (body) {
            body.scrollTop = 0;
        }
    }

    document.addEventListener('click', function (event) {
        var tab = event.target.closest ? event.target.closest('.jm [data-jm-tab]') : null;

        if (tab) {
            selectTab(tab);
            scrollTabsToTop(tab);
        }
    });

    document.addEventListener('keydown', function (event) {
        var tab = event.target.closest ? event.target.closest('.jm [data-jm-tab]') : null;
        var keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];

        if (!tab || keys.indexOf(event.key) === -1) {
            return;
        }

        var tabs = Array.prototype.slice.call(tab.closest('[role="tablist"]').querySelectorAll('[role="tab"]'));
        var at = tabs.indexOf(tab);
        var next = {
            ArrowLeft: tabs[(at - 1 + tabs.length) % tabs.length],
            ArrowRight: tabs[(at + 1) % tabs.length],
            Home: tabs[0],
            End: tabs[tabs.length - 1],
        }[event.key];

        event.preventDefault();
        selectTab(next);
        scrollTabsToTop(next);
        next.focus();
    });

    if (!root) {
        return;
    }

    var url = root.getAttribute('data-jm-fragment-url');
    var pageContent = root.querySelector('[data-jm-content]');
    var content = pageContent;
    var toggle = document.querySelector('[data-jm-live-toggle]');
    var enabled = readPreference();
    var failed = false;
    var receivedAt = Date.now();
    var pageReceivedAt = receivedAt;
    var generation = 0;
    var ageTimer = null;
    var timer = null;
    var inFlight = false;
    var fastTimer = null;
    var fastTries = 0;
    var fastRefused = false;
    var liveRefused = false;
    var sorts = readSorts();
    var resorted = false;
    var tv = null;
    var plainTv = root.hasAttribute('data-jm-tv-plain');
    var renderedPeriod = document.querySelector('a[data-jm-period][aria-current]');
    var chosenPeriod = null;

    if (!url || !content) {
        return;
    }

    var scope = root.closest('.jm') || document;
    var dialog = scope.querySelector('dialog[data-jm-dialog]');
    var pressedOutside = false;
    var opening = null;
    var openedBy = null;

    if (dialog && typeof dialog.showModal !== 'function') {
        dialog = null;
    }

    function readPreference() {
        try {
            return window.localStorage.getItem(STORAGE_KEY) !== 'off';
        } catch (e) {
            return true;
        }
    }

    function writePreference(value) {
        try {
            window.localStorage.setItem(STORAGE_KEY, value ? 'on' : 'off');
        } catch (e) {
            // storage blocked: the choice lasts until the page is left
        }
    }

    function readSorts() {
        var kept = {};

        try {
            var stored = JSON.parse(window.localStorage.getItem(SORTS_KEY)) || {};

            Object.keys(stored).forEach(function (card) {
                if (typeof stored[card] === 'string' && SORT.test(stored[card])) {
                    kept[card] = stored[card];
                }
            });
        } catch (e) {
            // storage blocked or unreadable: every card keeps its default sort
        }

        return kept;
    }

    function sortCard(button) {
        var selection = window.getSelection ? window.getSelection() : null;
        var card = button.closest('.jm-digest__part, .jm-digest');
        var menu = button.closest('[data-jm-sorts]');

        if (menu) {
            menu.hidePopover();
        }

        sorts = Object.assign(sorts, readSorts());
        sorts[button.getAttribute('data-jm-card')] = button.getAttribute('data-jm-card-sort');
        try {
            window.localStorage.setItem(SORTS_KEY, JSON.stringify(sorts));
        } catch (e) {
            // storage blocked: the choice lasts until the page is left
        }

        if (selection) {
            selection.removeAllRanges();
        }

        card.setAttribute('aria-busy', 'true');

        if (inFlight) {
            resorted = true;
        } else {
            loadSorted();
        }
    }

    function loadSorted() {
        resorted = false;
        load(true, true);
    }

    function endSorting() {
        var cards = pageContent.querySelectorAll('.jm-digest[aria-busy], .jm-digest__part[aria-busy]');

        for (var i = 0; i < cards.length; i++) {
            cards[i].removeAttribute('aria-busy');
        }
    }

    function markFailed(value) {
        failed = value;
        render();
    }

    function age() {
        return Math.max(0, Date.now() - receivedAt);
    }

    function duration(milliseconds) {
        var seconds = Math.floor(milliseconds / SECOND);

        if (seconds < 60) {
            return seconds + ' s';
        }

        return seconds < 3600 ? Math.floor(seconds / 60) + ' min' : Math.floor(seconds / 3600) + ' h';
    }

    function render() {
        var state = liveRefused || (enabled && failed) ? 'failed' : enabled ? 'live' : 'paused';

        root.toggleAttribute('data-jm-stale', state === 'failed');

        if (!toggle) {
            return;
        }

        var elapsed = age();
        var fresh = elapsed < SECOND;
        var widest = duration(59 * 60 * SECOND);
        var retrying = liveRefused ? '' : ' · retrying';
        var texts = {
            live: ['Live', fresh ? 'updated just now' : 'updated ' + duration(elapsed) + ' ago', 'updated ' + widest + ' ago'],
            paused: ['Paused', fresh ? 'data from just now' : 'data from ' + duration(elapsed) + ' ago', 'data from ' + widest + ' ago'],
            failed: ['Not updated', 'for ' + duration(Math.max(elapsed, SECOND)) + retrying, 'for ' + widest + retrying],
        };

        toggle.setAttribute('data-jm-live-state', state);
        toggle.title = state !== 'failed' ? '' : liveRefused ? 'Refresh stopped: turn Live on again or reload the page' : 'Last refresh failed, retrying';
        writeText('[data-jm-live-word]', texts[state][0]);
        writeText('[data-jm-live-age]', texts[state][1]);
        writeText('[data-jm-live-room]', texts[state][2]);
    }

    function writeText(selector, text) {
        var element = toggle.querySelector(selector);

        if (element && element.textContent !== text) {
            element.textContent = text;
        }
    }

    function tickAge() {
        window.clearTimeout(ageTimer);
        ageTimer = null;
        render();

        if (toggle && !document.hidden && root.isConnected) {
            ageTimer = window.setTimeout(tickAge, SECOND - age() % SECOND);
        }
    }

    function restartProgress() {
        var progress = toggle ? toggle.querySelector('[data-jm-live-progress]') : null;

        if (progress) {
            progress.style.animation = 'none';
            void progress.offsetWidth;
            progress.style.animation = '';
        }
    }

    function hasSelectionInside(element) {
        var selection = window.getSelection ? window.getSelection() : null;

        return selection !== null && !selection.isCollapsed && selection.containsNode(element, true);
    }

    function openKeys() {
        var keys = [];
        var details = content.querySelectorAll('details[data-jm-key]');

        for (var i = 0; i < details.length; i++) {
            if (details[i].open) {
                keys.push(details[i].getAttribute('data-jm-key'));
            }
        }

        return keys;
    }

    function reopen(keys) {
        if (keys.length === 0) {
            return;
        }

        var details = content.querySelectorAll('details[data-jm-key]');

        for (var i = 0; i < details.length; i++) {
            if (keys.indexOf(details[i].getAttribute('data-jm-key')) !== -1) {
                details[i].open = true;
            }
        }
    }

    function frame() {
        return dialog ? dialog.querySelector('[data-jm-modal-content]') : null;
    }

    function fragmentUrl() {
        if (content === dialog) {
            return new URL(frame().getAttribute('data-jm-fragment-url'), window.location.href).toString();
        }

        var fragment = new URL(url, window.location.href);
        var page = new URL(window.location.href).searchParams;

        for (var i = 0; i < PAGE_PARAMETERS.length; i++) {
            if (page.has(PAGE_PARAMETERS[i])) {
                fragment.searchParams.set(PAGE_PARAMETERS[i], page.get(PAGE_PARAMETERS[i]));
            }
        }

        Object.keys(sorts).forEach(function (card) {
            fragment.searchParams.set('sorts[' + card + ']', sorts[card]);
        });

        if (isAwaited()) {
            fragment.searchParams.set('cards', '1');
        }

        return fragment.toString();
    }

    function isAwaited() {
        return pageContent.querySelector('[data-jm-awaited]') !== null;
    }

    function isCurrent(target) {
        try {
            return fragmentUrl() === target;
        } catch (e) {
            return false;
        }
    }

    function findIn(parent, selector, attribute, value) {
        var candidates = parent.querySelectorAll(selector);

        for (var i = 0; i < candidates.length; i++) {
            if (candidates[i].getAttribute(attribute) === value) {
                return candidates[i];
            }
        }

        return null;
    }

    function focusedIdentity() {
        var active = document.activeElement;

        if (!active || !content.contains(active)) {
            return null;
        }

        var details = active.tagName === 'SUMMARY' ? active.parentNode : null;

        return {
            id: active.id || null,
            key: details && details.tagName === 'DETAILS' ? details.getAttribute('data-jm-key') : null,
            href: active.getAttribute('href'),
        };
    }

    function restoreFocus(identity) {
        if (!identity) {
            return;
        }

        var element = identity.id ? findIn(content, '[id]', 'id', identity.id) : null;

        if (!element && identity.key) {
            var details = findIn(content, 'details[data-jm-key]', 'data-jm-key', identity.key);
            element = details ? details.querySelector('summary') : null;
        }

        if (!element && identity.href) {
            element = findIn(content, 'a[href]', 'href', identity.href);
        }

        if (element) {
            element.focus({ preventScroll: true });
        }
    }

    function focusedRow() {
        var active = document.activeElement;
        var row = active && content.contains(active) ? active.closest(ROWS) : null;

        return row ? { index: Array.prototype.indexOf.call(content.querySelectorAll(ROWS), row), scrollLeft: row.scrollLeft } : null;
    }

    function revealCurrentRows(kept) {
        var rows = content.querySelectorAll(ROWS);

        for (var r = 0; r < rows.length; r++) {
            if (!rows[r].contains(document.activeElement)) {
                reveal(rows[r], rows[r].querySelector('[aria-current]'));
            } else if (kept && kept.index === r) {
                rows[r].scrollLeft = kept.scrollLeft;
            }
        }
    }

    function replaceContent(html) {
        var wraps = content.querySelectorAll(SCROLLERS);
        var scrollLefts = {};
        for (var w = 0; w < wraps.length; w++) {
            scrollLefts[wraps[w].id] = wraps[w].scrollLeft;
        }
        var bodies = content.querySelectorAll('.jm-dcard__body[id]');
        var scrollTops = {};
        for (var b = 0; b < bodies.length; b++) {
            scrollTops[bodies[b].id] = bodies[b].scrollTop;
        }
        var selectedTabs = content.querySelectorAll('[data-jm-tab][aria-selected="true"]');
        var tabIds = [];
        for (var s = 0; s < selectedTabs.length; s++) {
            tabIds.push(selectedTabs[s].id);
        }
        var focused = focusedIdentity();
        var row = focusedRow();
        var opened = openKeys();
        var node = currentNode();
        var body = content.querySelector('[data-jm-modal-body]');
        var shownModal = body ? frame().getAttribute('data-jm-modal-content') : null;
        var scrollTop = body ? body.scrollTop : 0;
        var awaited = content === pageContent && isAwaited();
        var tipId = tipOpener ? tipOpener.id : null;
        var menu = openSorts();

        content.innerHTML = html;

        body = content.querySelector('[data-jm-modal-body]');
        if (body && shownModal === frame().getAttribute('data-jm-modal-content')) {
            body.scrollTop = scrollTop;
        }

        reopen(opened);
        restoreFolds(content);
        showAvatars(content);
        showTimes(content);

        for (s = 0; s < tabIds.length; s++) {
            var tab = findIn(content, '[data-jm-tab]', 'id', tabIds[s]);
            if (tab) {
                selectTab(tab);
            }
        }

        bodies = content.querySelectorAll('.jm-dcard__body[id]');
        for (b = 0; b < bodies.length; b++) {
            if (Object.prototype.hasOwnProperty.call(scrollTops, bodies[b].id)) {
                bodies[b].scrollTop = scrollTops[bodies[b].id];
            }
        }

        wraps = content.querySelectorAll(SCROLLERS);
        for (w = 0; w < wraps.length; w++) {
            if (Object.prototype.hasOwnProperty.call(scrollLefts, wraps[w].id)) {
                wraps[w].scrollLeft = scrollLefts[wraps[w].id];
            }
        }

        reopenSorts(menu ? menu.id : null, focused);
        restoreFocus(focused);
        reopenTip(tipId);
        followCurve();
        revealCurrentRows(row);
        fillSlots();
        showPins();
        keepOpening();
        tellNodeChange(node);
        receivedAt = Date.now();
        if (content === pageContent) {
            pageReceivedAt = receivedAt;
        }
        tickAge();
        restartProgress();

        if (awaited || !isReading()) {
            fastTries = 0;
        }
    }

    function fillSlots() {
        var templates = content.querySelectorAll('template[data-jm-slot-content]');

        for (var i = 0; i < templates.length; i++) {
            var slot = findIn(document, '[data-jm-slot]', 'data-jm-slot', templates[i].getAttribute('data-jm-slot-content'));

            if (slot && slot.innerHTML !== templates[i].innerHTML) {
                fillSlot(slot, templates[i].innerHTML);
            }
        }
    }

    function fillSlot(slot, html) {
        var active = document.activeElement;
        var focused = active && slot.contains(active) ? { id: active.id || null, href: active.getAttribute('href') } : null;
        var popover = slot.querySelector('[popover]');
        var opened = popover && isOpen(popover) ? { id: popover.id, scrollTop: popover.scrollTop, place: popover.style.cssText } : null;
        var tabs = slot.querySelector('.jm-tabs__list');
        var scrollLeft = tabs ? tabs.scrollLeft : 0;

        slot.innerHTML = html;
        slot.removeAttribute('data-jm-open');
        tabs = slot.querySelector('.jm-tabs__list');

        if (tabs) {
            tabs.scrollLeft = scrollLeft;
        }

        popover = opened ? findIn(slot, '[popover]', 'id', opened.id) : null;

        if (popover) {
            var toggler = togglerOf(popover);

            // the popover gives the focus back, once closed, to what held it when it opened
            if (focused && toggler) {
                toggler.focus({ preventScroll: true });
            }

            popover.style.cssText = opened.place;
            popover.showPopover();
            popover.scrollTop = opened.scrollTop;
        }

        var element = focused && focused.id ? findIn(slot, '[id]', 'id', focused.id) : null;

        if (!element && focused && focused.href) {
            element = findIn(slot, 'a[href]', 'href', focused.href);
        }

        if (element) {
            element.focus({ preventScroll: true });
        }
    }

    function currentNode() {
        var element = content.querySelector('[data-jm-node]');

        return element ? element.getAttribute('data-jm-node') : '';
    }

    function tellNodeChange(previous) {
        var node = currentNode();
        var mention = content.querySelector('[data-jm-node-changed]');

        if (previous !== '' && node !== '' && previous !== node && mention) {
            mention.hidden = false;
        }
    }

    function isReading() {
        return content.querySelector('[data-jm-reading]') !== null;
    }

    function hasFastTriesLeft() {
        return !fastRefused && !liveRefused && isReading() && fastTries < FAST_TRIES;
    }

    function scheduleFastTry(delay) {
        window.clearTimeout(fastTimer);
        fastTimer = null;

        if (!document.hidden && root.isConnected && hasFastTriesLeft()) {
            fastTimer = window.setTimeout(fastTry, delay);
        }
    }

    function fastTry() {
        fastTimer = null;

        if (!root.isConnected) {
            stop();

            return;
        }

        if (inFlight || document.hidden) {
            return;
        }

        fastTries++;

        if (hasSelectionInside(content)) {
            settle();

            return;
        }

        load(true);
    }

    function settle(delay) {
        scheduleFastTry(delay === undefined ? FAST_DELAY : delay);
        showRestLink();
    }

    function showRestLink() {
        var link = content.querySelector('[data-jm-rest]');

        if (link) {
            (link.closest('.jm-rest') || link).hidden = enabled || hasFastTriesLeft();
        }
    }

    function isConfirming() {
        var confirm = content.querySelector('[data-jm-confirm]');

        return confirm !== null && isOpen(confirm);
    }

    function refresh() {
        if (!root.isConnected) {
            stop();

            return;
        }

        if (!enabled || liveRefused || inFlight || document.hidden || hasSelectionInside(content) || isConfirming()) {
            return;
        }

        load(false);
    }

    function load(forced, sorting) {
        var target;
        var asked = generation;
        var answered = false;

        function mark(failed) {
            if (enabled || !forced) {
                markFailed(failed);
            }
        }

        try {
            target = fragmentUrl();
        } catch (e) {
            mark(true);
            settle();

            return;
        }

        inFlight = true;

        var aborter = new AbortController();
        var late = window.setTimeout(function () {
            mark(true);
        }, LATE);
        // PHP does not see the abort and may still hold the request: each try can take one more worker
        var limit = window.setTimeout(function () {
            aborter.abort();
        }, TIMEOUT);

        fetch(target, {
            signal: aborter.signal,
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual',
            headers: { Accept: 'text/html' },
        })
            .then(function (response) {
                if (response.type === 'opaqueredirect' || response.status === 401 || response.status === 403 || response.status === 404) {
                    if (forced) {
                        fastRefused = true;
                        mark(true);

                        return null;
                    }

                    liveRefused = true;
                    stop();

                    // the page loads but its content is refused: a reload would only start over
                    if (fastRefused) {
                        mark(true);
                    } else {
                        window.location.reload();
                    }

                    return null;
                }

                mark(!response.ok);

                return response.ok ? response.text() : null;
            })
            .then(function (html) {
                answered = html !== null;

                if (answered && asked === generation && isCurrent(target) && (enabled || forced) && !hasSelectionInside(content) && !isConfirming()) {
                    replaceContent(html);
                }
            })
            .catch(function () {
                mark(true);
            })
            .then(function () {
                window.clearTimeout(late);
                window.clearTimeout(limit);
                inFlight = false;

                if (chosenPeriod && (asked !== generation || !isCurrent(target) || !(enabled || forced))) {
                    resorted = true;
                }

                if (resorted && content === pageContent) {
                    loadSorted();

                    return;
                }

                if (sorting && !answered && content === pageContent) {
                    window.location.reload();

                    return;
                }

                endSorting();

                if (asked !== generation) {
                    refresh();
                } else {
                    markChosenPeriod(null);
                }

                settle();
            });
    }

    function start() {
        stop();

        if (enabled && !liveRefused && !document.hidden) {
            timer = window.setInterval(refresh, INTERVAL);
        }
    }

    function stop() {
        if (timer !== null) {
            window.clearInterval(timer);
            timer = null;
        }
    }

    function applyLive() {
        markFailed(false);
        start();
        refresh();
        showRestLink();
    }

    function offerTv() {
        var button = document.querySelector('[data-jm-tv-toggle]');

        if (!button || !root.querySelector('[data-jm-tv-head]') || !document.fullscreenEnabled) {
            return;
        }

        var scrolled = 0;

        button.hidden = false;

        button.addEventListener('click', function () {
            if (tv) {
                document.exitFullscreen();

                return;
            }

            scrolled = window.scrollY;
            root.requestFullscreen().catch(function () {
                // refused by the browser: the page stays as it is
            });
        });

        document.addEventListener('click', function (event) {
            var link = tv && !liveRefused && isPlainClick(event) ? event.target.closest('a[data-jm-period]') : null;

            if (link) {
                event.preventDefault();
                choosePeriod(link);
            }
        });

        document.addEventListener('fullscreenchange', function () {
            if (document.fullscreenElement === root && !tv) {
                enterTv(button);
                nameTvButton(button, 'Leave TV mode');
            } else if (document.fullscreenElement !== root && tv) {
                leaveTv();
                nameTvButton(button, 'TV mode');
                button.focus({ preventScroll: true });
                window.scrollTo(0, scrolled);
            }
        });

        window.addEventListener('resize', fitTv);

        root.addEventListener('mousemove', function () {
            if (tv) {
                waitForIdle();
            }
        });
    }

    function nameTvButton(button, name) {
        button.setAttribute('aria-label', name);
        button.title = name;
    }

    // without loading the page of the link, which would leave the full screen
    function choosePeriod(link) {
        var address = new URL(window.location.href);
        var selection = window.getSelection ? window.getSelection() : null;

        address.searchParams.set('period', link.getAttribute('data-jm-period'));
        window.history.replaceState(window.history.state, '', address.toString());
        showPeriod();
        markChosenPeriod(link);
        markOpening(null);

        if (selection) {
            selection.removeAllRanges();
        }

        generation++;

        if (enabled) {
            refresh();
        } else if (inFlight) {
            resorted = true;
        } else {
            loadSorted();
        }
    }

    function markChosenPeriod(link) {
        if (chosenPeriod) {
            chosenPeriod.removeAttribute('aria-busy');
        }

        chosenPeriod = link;

        if (chosenPeriod) {
            chosenPeriod.setAttribute('aria-busy', 'true');
        }
    }

    function showPeriod() {
        var period = new URL(window.location.href).searchParams.get('period');
        var chosen = findIn(document, 'a[data-jm-period]', 'data-jm-period', period) || renderedPeriod;
        var links = document.querySelectorAll('a[data-jm-period]');

        for (var i = 0; i < links.length; i++) {
            links[i].classList.toggle('is-active', links[i] === chosen);

            if (links[i] === chosen) {
                links[i].setAttribute('aria-current', 'true');
            } else {
                links[i].removeAttribute('aria-current');
            }
        }

        if (dialog && chosen) {
            var page = new URL(dialog.getAttribute('data-jm-page-url'), window.location.href);

            page.searchParams.set('period', chosen.getAttribute('data-jm-period'));
            dialog.setAttribute('data-jm-page-url', page.toString());
        }
    }

    function enterTv(button) {
        var page = document.documentElement.style;
        var head = root.querySelector('[data-jm-tv-head]');

        hidePopovers();
        tv = { live: enabled, overflow: page.overflow, gutter: page.scrollbarGutter, moved: [], idle: null, lock: null };
        moveToTv(document.querySelector('[data-jm-slot="version"]'), head);
        moveToTv(document.querySelector('[data-jm-slot="alerts"]'), head);
        moveToTv(button.closest('.jm-toolbar'), head);
        pageContent.inert = !plainTv;
        page.overflow = 'hidden';
        page.scrollbarGutter = 'auto';
        root.classList.add(plainTv ? 'jm-full' : 'jm-tv');
        fitTv();
        waitForIdle();
        keepAwake();

        if (!enabled || liveRefused) {
            enabled = true;
            liveRefused = false;
            applyLive();
        }
    }

    function leaveTv() {
        var left = tv;

        tv = null;
        window.clearTimeout(left.idle);
        hidePopovers();
        left.moved.forEach(function (move) {
            move.place.replaceWith(move.element);
        });
        pageContent.inert = false;
        document.documentElement.style.overflow = left.overflow;
        document.documentElement.style.scrollbarGutter = left.gutter;
        root.classList.remove('jm-tv', 'jm-full', 'jm-tv--idle');
        root.style.removeProperty('--jm-tv-zoom');

        if (left.lock) {
            left.lock.release();
        }

        if (!left.live) {
            enabled = false;
            applyLive();
        }
    }

    function hidePopovers() {
        var opened = document.querySelectorAll('[data-jm-raised], [data-jm-drawer], [data-jm-sorts], [data-jm-tabs-menu]');

        for (var i = 0; i < opened.length; i++) {
            if (isOpen(opened[i])) {
                opened[i].hidePopover();
            }
        }
    }

    function moveToTv(element, head) {
        if (element) {
            var place = document.createComment('');

            element.replaceWith(place);
            head.appendChild(element);
            tv.moved.push({ element: element, place: place });
        }
    }

    function fitTv() {
        if (tv && !plainTv) {
            root.style.setProperty('--jm-tv-zoom', Math.min(window.innerWidth / TV_WIDTH, window.innerHeight / TV_HEIGHT).toFixed(4));
        }
    }

    function waitForIdle() {
        window.clearTimeout(tv.idle);
        root.classList.remove('jm-tv--idle');
        tv.idle = window.setTimeout(function () {
            root.classList.add('jm-tv--idle');
        }, TV_IDLE);
    }

    function keepAwake() {
        var asked = tv;

        if (!asked || document.hidden || !navigator.wakeLock) {
            return;
        }

        navigator.wakeLock.request('screen').then(function (lock) {
            if (tv === asked) {
                asked.lock = lock;
            } else {
                lock.release();
            }
        }, function () {
            // refused by the browser: the screen follows the settings of the machine
        });
    }

    function isPlainClick(event) {
        return !event.defaultPrevented && event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey && Boolean(event.target.closest);
    }

    function sameAddress(a, b) {
        return new URL(a, window.location.href).toString() === new URL(b, window.location.href).toString();
    }

    function showAnchor(hash) {
        var anchor = hash && hash.length > 1 ? document.getElementById(decodeURIComponent(hash.slice(1))) : null;

        if (anchor && dialog.contains(anchor)) {
            anchor.scrollIntoView({ block: 'start' });
        }
    }

    function shown(fragment, address, hash) {
        var current = frame();

        content = dialog;
        document.title = (current && current.getAttribute('data-jm-title')) || document.title;

        if (address) {
            var entry = { jmModal: fragment };

            if (new URL(address, window.location.href).pathname === window.location.pathname) {
                window.history.replaceState(entry, '', address);
            } else {
                window.history.pushState(entry, '', address);
            }
        }

        if (!dialog.contains(document.activeElement)) {
            var close = dialog.querySelector('[data-jm-modal-close]');
            (close || dialog).focus({ preventScroll: true });
        }

        showAnchor(hash);
        fastTries = 0;
        start();
        settle();
    }

    function markOpening(link) {
        if (opening) {
            opening.removeAttribute('aria-busy');
        }

        opening = link;

        if (opening) {
            opening.setAttribute('aria-busy', 'true');
        }
    }

    function keepOpening() {
        if (opening && !opening.isConnected) {
            markOpening(document.getElementById(opening.id));
        }
    }

    function openModal(fragment, address, hash, link) {
        var current = frame();

        if (content === dialog && current && sameAddress(current.getAttribute('data-jm-fragment-url'), fragment)) {
            shown(fragment, address, hash);

            return;
        }

        var asked = ++generation;

        if (content !== dialog) {
            openedBy = link && link.id && pageContent.contains(link) ? link.id : null;
        }

        markOpening(link || null);

        fetch(new URL(fragment, window.location.href).toString(), {
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual',
            headers: { Accept: 'text/html' },
        })
            .then(function (response) {
                return response.ok ? response.text() : null;
            })
            .catch(function () {
                return null;
            })
            .then(function (html) {
                if (asked !== generation) {
                    return;
                }

                if (html === null) {
                    window.location.assign(address || window.location.href);

                    return;
                }

                markOpening(null);

                if (content === dialog) {
                    replaceContent(html);
                } else {
                    var alerts = document.querySelector('[data-jm-raised]');

                    if (alerts && isOpen(alerts)) {
                        alerts.hidePopover();
                    }

                    content = dialog;
                    dialog.innerHTML = html;
                    followCurve();
                    restoreFolds(dialog);
                    showAvatars(dialog);
                    showTimes(dialog);
                    showPins();
                    dialog.showModal();
                    receivedAt = Date.now();
                    tickAge();
                    restartProgress();
                }

                shown(fragment, address, hash);
            });
    }

    function closeModal(address) {
        if (content !== dialog) {
            return;
        }

        var current = frame();
        var opener = (openedBy && document.getElementById(openedBy)) || (current ? document.getElementById(current.getAttribute('data-jm-opener') || '') : null);

        openedBy = null;

        content = pageContent;
        generation++;
        markOpening(null);

        if (dialog.open) {
            dialog.close();
        }

        dialog.innerHTML = '';
        followCurve();
        document.title = dialog.getAttribute('data-jm-page-title') || document.title;

        if (address) {
            window.history.pushState({ jmModal: null }, '', address);
        }

        showPeriod();

        if (opener) {
            opener.focus({ preventScroll: true });
        }

        receivedAt = pageReceivedAt;
        fastTries = 0;
        tickAge();
        start();

        if (resorted && !inFlight) {
            loadSorted();
        } else {
            refresh();
        }

        settle(isAwaited() ? 0 : FAST_DELAY);
    }

    if (dialog) {
        if (dialog.hasAttribute('open') && frame()) {
            dialog.removeAttribute('open');
            dialog.showModal();
            content = dialog;
        }

        window.history.replaceState({ jmModal: content === dialog ? frame().getAttribute('data-jm-fragment-url') : null }, '');

        dialog.addEventListener('close', function () {
            closeModal(dialog.getAttribute('data-jm-page-url'));
        });

        dialog.addEventListener('mousedown', function (event) {
            pressedOutside = event.target === dialog;
        });

        dialog.addEventListener('click', function (event) {
            if (event.target === dialog && pressedOutside) {
                closeModal(dialog.getAttribute('data-jm-page-url'));
            }
        });

        document.addEventListener('click', function (event) {
            if (!isPlainClick(event)) {
                return;
            }

            var close = event.target.closest('[data-jm-modal-close]');
            var link = event.target.closest('a[data-jm-modal]');

            if (close && dialog.contains(close)) {
                event.preventDefault();
                closeModal(dialog.getAttribute('data-jm-page-url'));
            } else if (link && (scope.contains(link) || link.closest('[data-jm-slot]'))) {
                event.preventDefault();

                if (link !== opening) {
                    openModal(link.getAttribute('data-jm-modal'), link.href, link.hash, link);
                }
            }
        });

        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                markOpening(null);
            }
        });

        window.addEventListener('popstate', function (event) {
            var state = event.state;

            if (!state || !Object.prototype.hasOwnProperty.call(state, 'jmModal')) {
                return;
            }

            if (state.jmModal) {
                openModal(state.jmModal, null, window.location.hash);
            } else {
                closeModal(null);
            }
        });
    }

    if (toggle) {
        toggle.hidden = false;

        toggle.addEventListener('click', function () {
            enabled = liveRefused || !enabled;
            liveRefused = false;
            writePreference(enabled);

            if (tv) {
                tv.live = enabled;
            }

            applyLive();
        });
    }

    offerTv();

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            stop();
        } else {
            start();
            refresh();
            keepAwake();
        }

        tickAge();
        scheduleFastTry(0);
    });

    pageContent.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-jm-card-sort]') : null;

        if (button) {
            sortCard(button);
        }
    });

    start();
    tickAge();
    showRestLink();
    scheduleFastTry(0);

    if (content === pageContent && !isAwaited() && Object.keys(sorts).length > 0 && pageContent.querySelector('[data-jm-card-sort]')) {
        load(true);
    }
})();
