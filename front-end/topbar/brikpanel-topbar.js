/**
 * BrikPanel Global Topbar
 *
 * - Relocates the BrikPanel search overlay out of #wpadminbar so it still
 *   opens when the admin bar is hidden.
 * - Wires dropdown menus (Create, notifications, user).
 * - Polls the `brikpanel_topbar_stats` endpoint every 30s for today's
 *   revenue / orders / conversion / live visitors / pending order counts.
 *
 * @since 2.2.3
 */
(function () {
    'use strict';

    var topbarInterval = null;

    document.addEventListener('DOMContentLoaded', function () {
        initTopbar();

        // Pause polling when tab is hidden to save resources.
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden') {
                stopTopbarPolling();
            } else {
                fetchTopbarStats();
                startTopbarPolling();
            }
        });
    });

    function initTopbar() {
        var topbar = document.getElementById('brikpanel-topbar');
        if (!topbar) return;

        initMobileMenu();

        // Ctrl/Cmd key label inside the search chip.
        var modKey = document.getElementById('brikpanel-topbar-kbd-mod');
        if (modKey) {
            var isMac = false;
            if (navigator.userAgentData) {
                isMac = navigator.userAgentData.platform === 'macOS';
            } else {
                isMac = /Mac|iPod|iPhone|iPad/.test(navigator.userAgent);
            }
            modKey.innerHTML = isMac ? '&#8984;' : 'Ctrl';
        }

        // Relocate the BrikPanel search overlay out of #wpadminbar (which is
        // display:none when the topbar is active) so Ctrl+K and our button
        // can still open it.
        var overlay = document.querySelector('.brikpanel-search-overlay');
        if (overlay && overlay.parentElement && overlay.parentElement.closest('#wpadminbar')) {
            document.body.appendChild(overlay);
        }

        // Search trigger → open the existing BrikPanel search modal.
        var searchBtn = document.getElementById('brikpanel-topbar-search');
        if (searchBtn) {
            searchBtn.addEventListener('click', function () {
                var ov = document.querySelector('.brikpanel-search-overlay');
                var input = document.querySelector('.brikpanel-search-modal input');
                if (ov) ov.classList.remove('hidden');
                if (input) input.focus();
            });
        }

        // Dropdown toggles.
        var toggles = topbar.querySelectorAll('[data-topbar-toggle]');
        toggles.forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                var menu = btn.closest('.brikpanel-topbar-menu');
                if (!menu) return;
                var isOpen = menu.classList.contains('is-open');
                closeAllTopbarMenus();
                if (!isOpen) {
                    menu.classList.add('is-open');
                    btn.setAttribute('aria-expanded', 'true');
                }
            });
        });

        document.addEventListener('click', function (e) {
            if (!e.target.closest('.brikpanel-topbar-menu')) {
                closeAllTopbarMenus();
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeAllTopbarMenus();
        });

        fetchTopbarStats();
        startTopbarPolling();
    }

    /**
     * Mobile hamburger → toggles the off-canvas WP sidebar.
     * Replaces the WP admin-bar's `#wp-admin-bar-menu-toggle`, which is gone
     * because we hide #wpadminbar entirely.
     */
    function initMobileMenu() {
        var btn = document.getElementById('brikpanel-topbar-menu-btn');
        if (!btn) return;

        // Insert a backdrop so tapping outside the sidebar closes it.
        var backdrop = document.createElement('div');
        backdrop.className = 'brikpanel-topbar-mobile-backdrop';
        backdrop.id = 'brikpanel-topbar-mobile-backdrop';
        document.body.appendChild(backdrop);

        var setOpen = function (open) {
            document.body.classList.toggle('brikpanel-mobile-nav-open', open);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        };

        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            setOpen(!document.body.classList.contains('brikpanel-mobile-nav-open'));
        });
        backdrop.addEventListener('click', function () { setOpen(false); });

        // Close when navigating via a sidebar link (small screens).
        document.addEventListener('click', function (e) {
            if (!document.body.classList.contains('brikpanel-mobile-nav-open')) return;
            var link = e.target.closest('#adminmenu a, #brikpanel-navigation a');
            if (link) setOpen(false);
        });

        // Auto-close when resizing back up to desktop.
        window.addEventListener('resize', function () {
            if (window.innerWidth > 782 && document.body.classList.contains('brikpanel-mobile-nav-open')) {
                setOpen(false);
            }
        });

        // Escape closes the sidebar too.
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && document.body.classList.contains('brikpanel-mobile-nav-open')) {
                setOpen(false);
            }
        });
    }

    function closeAllTopbarMenus() {
        var topbar = document.getElementById('brikpanel-topbar');
        if (!topbar) return;
        topbar.querySelectorAll('.brikpanel-topbar-menu.is-open').forEach(function (menu) {
            menu.classList.remove('is-open');
            var btn = menu.querySelector('[data-topbar-toggle]');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        });
    }

    function startTopbarPolling() {
        stopTopbarPolling();
        topbarInterval = setInterval(fetchTopbarStats, 30000);
    }

    function stopTopbarPolling() {
        if (topbarInterval) {
            clearInterval(topbarInterval);
            topbarInterval = null;
        }
    }

    function fetchTopbarStats() {
        var cfg = window.brikpanelTopbar || {};
        if (!cfg.ajax_url || !cfg.nonce) return;

        var body = new URLSearchParams();
        body.append('action', 'brikpanel_topbar_stats');
        body.append('security', cfg.nonce);

        fetch(cfg.ajax_url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (json) {
            if (!json || !json.success || !json.data) return;
            renderTopbarStats(json.data);
        })
        .catch(function () { /* silent */ });
    }

    function renderTopbarStats(data) {
        var liveCount = document.getElementById('brikpanel-topbar-live-count');
        var livePill  = document.getElementById('brikpanel-topbar-live');
        if (liveCount) liveCount.textContent = formatNumber(data.live || 0);
        if (livePill) {
            if ((data.live || 0) > 0) livePill.classList.remove('is-empty');
            else livePill.classList.add('is-empty');
        }

        var n = data.notifications || {};
        setText('brikpanel-topbar-notif-processing', formatNumber(n.processing || 0));
        setText('brikpanel-topbar-notif-pending',    formatNumber(n.pending    || 0));
        setText('brikpanel-topbar-notif-onhold',     formatNumber(n.onhold     || 0));
        setText('brikpanel-topbar-notif-oos',        formatNumber(n.oos        || 0));
        setText('brikpanel-topbar-notif-customers',  formatNumber(n.customers  || 0));

        // Mark rows with actual counts so they highlight.
        ['processing', 'pending', 'onhold', 'oos', 'customers'].forEach(function (k) {
            var el = document.getElementById('brikpanel-topbar-notif-' + k);
            if (!el) return;
            var row = el.closest('.brikpanel-topbar-dropdown-row');
            if (!row) return;
            if ((n[k] || 0) > 0) row.setAttribute('data-has-count', 'true');
            else row.removeAttribute('data-has-count');
        });

        var badge = document.getElementById('brikpanel-topbar-notif-badge');
        if (badge) {
            var total = (n.processing || 0) + (n.pending || 0) + (n.onhold || 0);
            if (total > 0) {
                badge.hidden = false;
                badge.textContent = total > 99 ? '99+' : String(total);
            } else {
                badge.hidden = true;
            }
        }
    }

    function setText(id, value) {
        var el = document.getElementById(id);
        if (!el) return;
        if (value == null) { el.textContent = '—'; return; }
        if (typeof value === 'string' && value.indexOf('<') !== -1) {
            el.innerHTML = value;
        } else {
            el.textContent = String(value);
        }
    }

    function formatNumber(n) {
        n = Number(n) || 0;
        return n.toLocaleString();
    }

})();
