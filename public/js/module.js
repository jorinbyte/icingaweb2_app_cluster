(function (Icinga, $) {
    'use strict';

    var SVG_NS = 'http://www.w3.org/2000/svg';
    var NODE_W = 240;
    var NODE_H = 104;
    var INSPECTOR_PAGE_SIZE = 25;

    var STATUS_COLORS = {
        ok: '#44bb77',
        warning: '#ffaa44',
        critical: '#ff5566',
        pending: '#77aaff'
    };

    function safeStatus(raw) {
        return Object.prototype.hasOwnProperty.call(STATUS_COLORS, raw) ? raw : 'pending';
    }

    function createEl(tag, className, textContent) {
        var el = document.createElement(tag);
        if (className) {
            el.className = className;
        }
        if (textContent !== undefined && textContent !== null) {
            el.textContent = String(textContent);
        }
        return el;
    }

    function createSvgEl(tag, attrs, textContent) {
        var el = document.createElementNS(SVG_NS, tag);
        if (attrs) {
            for (var k in attrs) {
                if (Object.prototype.hasOwnProperty.call(attrs, k) && attrs[k] !== null && attrs[k] !== undefined) {
                    el.setAttribute(k, String(attrs[k]));
                }
            }
        }
        if (textContent !== undefined && textContent !== null) {
            el.textContent = String(textContent);
        }
        return el;
    }

    function clearEl(el) {
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function truncate(str, maxLen) {
        var s = String(str || '');
        return s.length > maxLen ? s.slice(0, maxLen - 1) + '\u2026' : s;
    }

    function safeSameOriginUrl(baseUrl, params) {
        try {
            var u = new URL(baseUrl, window.location.origin);
            if ((u.protocol !== 'http:' && u.protocol !== 'https:') || u.origin !== window.location.origin) {
                return '#';
            }
            if (params) {
                for (var k in params) {
                    if (Object.prototype.hasOwnProperty.call(params, k)) {
                        u.searchParams.set(k, String(params[k]));
                    }
                }
            }
            return u.pathname + u.search;
        } catch (e) {
            return '#';
        }
    }

    function fetchJson(url) {
        return fetch(url, {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (resp) {
            if (!resp.ok) {
                return null;
            }
            var ct = resp.headers.get('content-type') || '';
            if (ct.toLowerCase().indexOf('application/json') === -1) {
                return null;
            }
            return resp.json();
        });
    }

    /**
     * Interactive SVG Cluster Relationship Map controller.
     *
     * Holds only lightweight cluster & link summaries in memory; clicking a cluster or link
     * lazily fetches that single target's paginated hosts on demand.
     */
    function ClusterMapView(rootEl) {
        this.rootEl = rootEl;
        this.canvasEl = rootEl.querySelector('[data-ac-canvas]');
        this.svgEl = rootEl.querySelector('[data-ac-svg]');
        this.inspectorEl = rootEl.querySelector('[data-ac-inspector]');
        this.searchEl = rootEl.querySelector('[data-ac-search]');
        this.metaEl = rootEl.querySelector('[data-ac-meta]');

        this.dataUrl = rootEl.getAttribute('data-ac-data-url') || '';
        this.clusterDataUrl = rootEl.getAttribute('data-ac-cluster-data-url') || '';
        this.linkDataUrl = rootEl.getAttribute('data-ac-link-data-url') || '';
        this.clusterUrl = rootEl.getAttribute('data-ac-cluster-url') || '';
        this.hostUrl = rootEl.getAttribute('data-ac-host-url') || '';
        this.servicesUrl = rootEl.getAttribute('data-ac-services-url') || '';
        this.refreshSeconds = parseInt(rootEl.getAttribute('data-ac-refresh') || '30', 10) || 0;
        this.initialFocus = rootEl.getAttribute('data-ac-focus') || '';

        this.dataset = { clusters: [], links: [], summary: {} };
        this.positions = {};
        this.selectedClusterId = null;
        this.selectedLink = null;
        this.selectedLinkKey = null;
        this.inspectorProblemsOnly = false;
        this.inspectorPage = 1;
        this.inspectorReqSeq = 0;

        this.problemsOnly = false;
        this.sharedOnly = false;
        this.searchQuery = '';
        this.searchTimer = null;

        this.panX = 0;
        this.panY = 0;
        this.scale = 1;
        this.isDragging = false;
        this.dragStartX = 0;
        this.dragStartY = 0;
        this.dragMoved = false;
        this.hasFittedOnce = false;
        this.isFetching = false;
        this.pollTimer = null;
        this.isDestroyed = false;

        this.parseInitialData();
        this.bindEvents();
        this.render();

        if (this.initialFocus) {
            this.selectCluster(this.initialFocus, true);
        } else {
            this.fitToView();
        }

        if (this.refreshSeconds > 0 && this.dataUrl) {
            this.startPolling();
        }
    }

    ClusterMapView.prototype = {
        parseInitialData: function () {
            try {
                var raw = this.rootEl.getAttribute('data-ac-initial') || '{}';
                var parsed = JSON.parse(raw);
                if (parsed && Array.isArray(parsed.clusters)) {
                    this.dataset = parsed;
                }
            } catch (e) {
                this.dataset = { clusters: [], links: [], summary: {} };
            }
            // Free the raw serialized JSON string from the DOM attribute immediately
            this.rootEl.removeAttribute('data-ac-initial');
        },

        bindEvents: function () {
            var self = this;

            if (this.searchEl) {
                this.searchEl.addEventListener('input', function () {
                    if (self.searchTimer) {
                        window.clearTimeout(self.searchTimer);
                    }
                    self.searchTimer = window.setTimeout(function () {
                        self.searchTimer = null;
                        self.searchQuery = self.searchEl.value.trim().toLowerCase();
                        self.render();
                    }, 150);
                });
                this.searchEl.addEventListener('keydown', function (ev) {
                    if (ev.key === 'Enter') {
                        ev.preventDefault();
                        if (self.searchTimer) {
                            window.clearTimeout(self.searchTimer);
                            self.searchTimer = null;
                        }
                        self.searchQuery = self.searchEl.value.trim().toLowerCase();
                        self.render();
                        var vis = self.getVisibleData();
                        if (vis.clusters.length > 0) {
                            self.selectCluster(vis.clusters[0].id, true);
                        }
                    }
                });
            }

            var toggles = this.rootEl.querySelectorAll('[data-ac-toggle]');
            for (var i = 0; i < toggles.length; i++) {
                (function (btn) {
                    btn.addEventListener('click', function () {
                        var mode = btn.getAttribute('data-ac-toggle');
                        if (mode === 'problems') {
                            self.problemsOnly = !self.problemsOnly;
                            btn.classList.toggle('ac-btn-active', self.problemsOnly);
                            btn.setAttribute('aria-pressed', self.problemsOnly ? 'true' : 'false');
                        } else if (mode === 'shared') {
                            self.sharedOnly = !self.sharedOnly;
                            btn.classList.toggle('ac-btn-active', self.sharedOnly);
                            btn.setAttribute('aria-pressed', self.sharedOnly ? 'true' : 'false');
                        }
                        self.render();
                        self.fitToView();
                    });
                })(toggles[i]);
            }

            var actions = this.rootEl.querySelectorAll('[data-ac-action]');
            for (var j = 0; j < actions.length; j++) {
                (function (btn) {
                    btn.addEventListener('click', function () {
                        var act = btn.getAttribute('data-ac-action');
                        if (act === 'zoom-in') {
                            self.zoomBy(1.2);
                        } else if (act === 'zoom-out') {
                            self.zoomBy(1 / 1.2);
                        } else if (act === 'fit') {
                            self.fitToView();
                        } else if (act === 'refresh') {
                            self.fetchLiveData(true);
                        }
                    });
                })(actions[j]);
            }

            // Pan & Zoom on canvas
            this.canvasEl.addEventListener('mousedown', function (ev) {
                if (ev.button !== 0) {
                    return;
                }
                if (ev.target && ev.target.closest && (ev.target.closest('.ac-svg-node') || ev.target.closest('.ac-svg-edge-group'))) {
                    return;
                }
                self.isDragging = true;
                self.dragMoved = false;
                self.dragStartX = ev.clientX - self.panX;
                self.dragStartY = ev.clientY - self.panY;
                self.canvasEl.classList.add('ac-dragging');
            });

            this._onMouseMove = function (ev) {
                if (!self.isDragging) {
                    return;
                }
                var nx = ev.clientX - self.dragStartX;
                var ny = ev.clientY - self.dragStartY;
                if (Math.abs(nx - self.panX) > 3 || Math.abs(ny - self.panY) > 3) {
                    self.dragMoved = true;
                }
                self.panX = nx;
                self.panY = ny;
                self.applyTransform();
            };

            this._onMouseUp = function () {
                if (!self.isDragging) {
                    return;
                }
                self.isDragging = false;
                self.canvasEl.classList.remove('ac-dragging');
                if (!self.dragMoved) {
                    self.clearSelection();
                }
            };

            window.addEventListener('mousemove', this._onMouseMove);
            window.addEventListener('mouseup', this._onMouseUp);

            this.canvasEl.addEventListener('wheel', function (ev) {
                ev.preventDefault();
                var rect = self.canvasEl.getBoundingClientRect();
                var cx = ev.clientX - rect.left;
                var cy = ev.clientY - rect.top;
                var factor = ev.deltaY < 0 ? 1.12 : (1 / 1.12);
                self.zoomAt(cx, cy, factor);
            }, { passive: false });
        },

        getVisibleData: function () {
            var allClusters = this.dataset.clusters || [];
            var allLinks = this.dataset.links || [];
            var q = this.searchQuery;
            var problemsOnly = this.problemsOnly;
            var sharedOnly = this.sharedOnly;

            var visibleClusters = [];
            var visibleMap = {};

            for (var i = 0; i < allClusters.length; i++) {
                var c = allClusters[i];
                if (problemsOnly && c.status !== 'critical' && c.status !== 'warning') {
                    continue;
                }
                if (sharedOnly && (!c.related_count || c.related_count === 0)) {
                    continue;
                }
                if (q !== '' && String(c.id || '').toLowerCase().indexOf(q) === -1) {
                    continue;
                }
                visibleClusters.push(c);
                visibleMap[c.id] = c;
            }

            var visibleLinks = [];
            for (var j = 0; j < allLinks.length; j++) {
                var lnk = allLinks[j];
                if (visibleMap[lnk.source] && visibleMap[lnk.target]) {
                    visibleLinks.push(lnk);
                }
            }

            return { clusters: visibleClusters, links: visibleLinks, map: visibleMap };
        },

        computeLayout: function (clusters, links) {
            var count = clusters.length;
            var pos = {};
            if (count === 0) {
                return pos;
            }
            if (count === 1) {
                pos[clusters[0].id] = { x: 0, y: 0 };
                return pos;
            }

            // Separate connected clusters (with shared hosts) and standalone clusters
            var connectedIds = {};
            for (var l = 0; l < links.length; l++) {
                connectedIds[links[l].source] = true;
                connectedIds[links[l].target] = true;
            }

            var connected = [];
            var isolated = [];
            for (var i = 0; i < count; i++) {
                if (connectedIds[clusters[i].id]) {
                    connected.push(clusters[i]);
                } else {
                    isolated.push(clusters[i]);
                }
            }

            // Place connected clusters on an inner circle or concentric rings for large graphs
            var maxY = 0;
            if (connected.length <= 120) {
                var innerR = Math.max(240, connected.length * 64);
                for (var c = 0; c < connected.length; c++) {
                    var angle = (2 * Math.PI * c) / connected.length - Math.PI / 2;
                    pos[connected[c].id] = {
                        x: Math.cos(angle) * innerR,
                        y: Math.sin(angle) * (innerR * 0.78)
                    };
                }

                // Lightweight deterministic overlap separation for small/medium graphs
                var minDistX = NODE_W + 70;
                var minDistY = NODE_H + 65;
                var iters = connected.length <= 40 ? 35 : 15;
                for (var iter = 0; iter < iters; iter++) {
                    for (var a = 0; a < connected.length; a++) {
                        for (var b = a + 1; b < connected.length; b++) {
                            var pA = pos[connected[a].id];
                            var pB = pos[connected[b].id];
                            var dx = pB.x - pA.x;
                            var dy = pB.y - pA.y;
                            var overlapX = minDistX - Math.abs(dx);
                            var overlapY = minDistY - Math.abs(dy);
                            if (overlapX > 0 && overlapY > 0) {
                                var pushX = (dx >= 0 ? 1 : -1) * (overlapX * 0.25);
                                var pushY = (dy >= 0 ? 1 : -1) * (overlapY * 0.25);
                                pA.x -= pushX;
                                pA.y -= pushY;
                                pB.x += pushX;
                                pB.y += pushY;
                            }
                        }
                    }
                }
                maxY = innerR * 0.85;
            } else {
                // O(N) concentric ring layout for very large topologies (>120 connected clusters)
                var ringIdx = 0;
                var placed = 0;
                while (placed < connected.length) {
                    var ringR = 320 + ringIdx * (NODE_W + 120);
                    var capacity = Math.max(8, Math.floor((2 * Math.PI * ringR) / (NODE_W + 50)));
                    var sliceCount = Math.min(capacity, connected.length - placed);
                    for (var s = 0; s < sliceCount; s++) {
                        var ang = (2 * Math.PI * s) / sliceCount - Math.PI / 2;
                        pos[connected[placed + s].id] = {
                            x: Math.cos(ang) * ringR,
                            y: Math.sin(ang) * ringR
                        };
                    }
                    placed += sliceCount;
                    maxY = ringR;
                    ringIdx++;
                }
            }

            // Place isolated clusters neatly in rows below or in a grid when none are connected
            if (isolated.length > 0) {
                var cols = Math.max(1, Math.min(6, Math.ceil(Math.sqrt(isolated.length))));
                var startY = connected.length > 0 ? (maxY + NODE_H + 90) : 0;
                var spacingX = NODE_W + 64;
                var spacingY = NODE_H + 54;
                for (var k = 0; k < isolated.length; k++) {
                    var col = k % cols;
                    var row = Math.floor(k / cols);
                    var rowWidth = (Math.min(cols, isolated.length - row * cols) - 1) * spacingX;
                    pos[isolated[k].id] = {
                        x: col * spacingX - rowWidth / 2,
                        y: startY + row * spacingY
                    };
                }
            }

            return pos;
        },

        render: function () {
            var self = this;
            var vis = this.getVisibleData();
            var clusters = vis.clusters;
            var links = vis.links;
            this.positions = this.computeLayout(clusters, links);

            if (this.metaEl) {
                var sum = this.dataset.summary || {};
                this.metaEl.textContent = clusters.length + ' clusters \u00b7 ' + links.length + ' shared links \u00b7 ' + (sum.multi_app_hosts || 0) + ' multi-app hosts';
            }

            clearEl(this.svgEl);

            if (clusters.length === 0) {
                var emptyText = createSvgEl('text', {
                    x: '50%',
                    y: '50%',
                    'text-anchor': 'middle',
                    'class': 'ac-svg-node-sub'
                }, 'No App Clusters match the current filter.');
                this.svgEl.appendChild(emptyText);
                return;
            }

            this.viewportG = createSvgEl('g', { 'data-ac-viewport': '1' });
            this.svgEl.appendChild(this.viewportG);

            // Build neighbor set when a cluster is selected
            var neighborSet = {};
            if (this.selectedClusterId) {
                neighborSet[this.selectedClusterId] = true;
                for (var n = 0; n < links.length; n++) {
                    if (links[n].source === this.selectedClusterId) {
                        neighborSet[links[n].target] = true;
                    } else if (links[n].target === this.selectedClusterId) {
                        neighborSet[links[n].source] = true;
                    }
                }
            }

            // Layer 1: Cross-cluster shared-host links
            var edgeLayer = createSvgEl('g', { 'class': 'ac-edge-layer' });
            for (var e = 0; e < links.length; e++) {
                var lnk = links[e];
                var p1 = this.positions[lnk.source];
                var p2 = this.positions[lnk.target];
                if (!p1 || !p2) {
                    continue;
                }

                var linkKey = lnk.source + '\0' + lnk.target;
                var isLinkHighlighted = this.selectedLinkKey === linkKey ||
                    (this.selectedClusterId && (lnk.source === this.selectedClusterId || lnk.target === this.selectedClusterId));
                var isLinkDimmed = (this.selectedClusterId || this.selectedLinkKey) && !isLinkHighlighted;

                var mx = (p1.x + p2.x) / 2;
                var my = (p1.y + p2.y) / 2;
                var dx = p2.x - p1.x;
                var dy = p2.y - p1.y;
                var len = Math.sqrt(dx * dx + dy * dy) || 1;
                var curveOffset = Math.min(48, len * 0.12);
                var cx = mx - (dy / len) * curveOffset;
                var cy = my + (dx / len) * curveOffset;

                var edgeGroup = createSvgEl('g', { 'class': 'ac-svg-edge-group' });
                var edgeClasses = ['ac-svg-edge', 'ac-edge-' + safeStatus(lnk.status)];
                if (isLinkHighlighted) { edgeClasses.push('ac-edge-highlighted'); }
                if (isLinkDimmed) { edgeClasses.push('ac-edge-dimmed'); }

                var strokeW = Math.min(6, 1.8 + lnk.shared_count * 0.8);
                var pathD = 'M ' + p1.x + ' ' + p1.y + ' Q ' + cx + ' ' + cy + ' ' + p2.x + ' ' + p2.y;
                var pathEl = createSvgEl('path', {
                    d: pathD,
                    'class': edgeClasses.join(' '),
                    'stroke-width': strokeW
                });
                edgeGroup.appendChild(pathEl);

                // Curve midpoint label pill
                var lx = 0.25 * p1.x + 0.5 * cx + 0.25 * p2.x;
                var ly = 0.25 * p1.y + 0.5 * cy + 0.25 * p2.y;
                var badgeText = lnk.shared_count === 1 ? '1 shared' : (lnk.shared_count + ' shared');
                var badgeW = Math.max(58, badgeText.length * 6.8 + 14);
                var badgeBg = createSvgEl('rect', {
                    x: lx - badgeW / 2,
                    y: ly - 10,
                    width: badgeW,
                    height: 20,
                    rx: 10,
                    'class': 'ac-svg-edge-label-bg',
                    opacity: isLinkDimmed ? '0.25' : '0.96'
                });
                var badgeTxt = createSvgEl('text', {
                    x: lx,
                    y: ly,
                    'class': 'ac-svg-edge-label-text',
                    opacity: isLinkDimmed ? '0.3' : '1'
                }, badgeText);

                edgeGroup.appendChild(badgeBg);
                edgeGroup.appendChild(badgeTxt);

                (function (linkObj, key) {
                    edgeGroup.addEventListener('click', function (ev) {
                        ev.stopPropagation();
                        self.selectLink(linkObj, key);
                    });
                })(lnk, linkKey);

                edgeLayer.appendChild(edgeGroup);
            }
            this.viewportG.appendChild(edgeLayer);

            // Layer 2: Cluster nodes
            var nodeLayer = createSvgEl('g', { 'class': 'ac-node-layer' });
            for (var c = 0; c < clusters.length; c++) {
                var cl = clusters[c];
                var pt = this.positions[cl.id];
                if (!pt) {
                    continue;
                }

                var st = safeStatus(cl.status);
                var nodeClasses = ['ac-svg-node'];
                if (this.selectedClusterId === cl.id) {
                    nodeClasses.push('ac-node-selected');
                }
                var isDimmed = false;
                if (this.selectedClusterId && !neighborSet[cl.id]) {
                    isDimmed = true;
                } else if (this.selectedLinkKey) {
                    var parts = this.selectedLinkKey.split('\0');
                    if (cl.id !== parts[0] && cl.id !== parts[1]) {
                        isDimmed = true;
                    }
                }
                if (isDimmed) {
                    nodeClasses.push('ac-node-dimmed');
                }

                var g = createSvgEl('g', {
                    'class': nodeClasses.join(' '),
                    transform: 'translate(' + (pt.x - NODE_W / 2) + ',' + (pt.y - NODE_H / 2) + ')'
                });

                // Card background
                g.appendChild(createSvgEl('rect', {
                    x: 0,
                    y: 0,
                    width: NODE_W,
                    height: NODE_H,
                    rx: 8,
                    'class': 'ac-svg-node-bg'
                }));

                // Left status accent strip
                g.appendChild(createSvgEl('rect', {
                    x: 0,
                    y: 0,
                    width: 6,
                    height: NODE_H,
                    rx: 3,
                    'class': 'ac-svg-node-accent-' + st
                }));

                // Cluster App ID title
                g.appendChild(createSvgEl('text', {
                    x: 16,
                    y: 25,
                    'class': 'ac-svg-node-title'
                }, truncate(cl.id, 21)));

                // Status badge pill top-right
                var pillW = 54;
                g.appendChild(createSvgEl('rect', {
                    x: NODE_W - pillW - 10,
                    y: 11,
                    width: pillW,
                    height: 18,
                    rx: 4,
                    fill: STATUS_COLORS[st],
                    opacity: '0.2'
                }));
                g.appendChild(createSvgEl('text', {
                    x: NODE_W - pillW / 2 - 10,
                    y: 23,
                    'text-anchor': 'middle',
                    fill: STATUS_COLORS[st],
                    'class': 'ac-svg-node-pill-text'
                }, st.toUpperCase()));

                // Metrics line
                var hc = cl.host_counts || {};
                var sc = cl.service_counts || {};
                var hostLabel = (hc.total || 0) + ((hc.total || 0) === 1 ? ' host' : ' hosts');
                if ((hc.multi_app || 0) > 0) {
                    hostLabel += ' \u00b7 ' + hc.multi_app + ' multi-app';
                }
                g.appendChild(createSvgEl('text', {
                    x: 16,
                    y: 46,
                    'class': 'ac-svg-node-sub'
                }, hostLabel));

                // Service summary line
                if ((sc.total || 0) > 0) {
                    var svcLine = 'Services: ' + (sc.ok || 0) + ' OK';
                    if ((sc.warning || 0) > 0) { svcLine += ', ' + sc.warning + ' WARN'; }
                    if ((sc.critical || 0) > 0) { svcLine += ', ' + sc.critical + ' CRIT'; }
                    if ((sc.unknown || 0) > 0) { svcLine += ', ' + sc.unknown + ' UNK'; }
                    g.appendChild(createSvgEl('text', {
                        x: 16,
                        y: 63,
                        'class': 'ac-svg-node-sub'
                    }, truncate(svcLine, 34)));
                }

                // Proportional health bar inside node
                var barX = 16;
                var barY = 76;
                var barW = NODE_W - 32;
                var barH = 7;
                g.appendChild(createSvgEl('rect', {
                    x: barX,
                    y: barY,
                    width: barW,
                    height: barH,
                    rx: 3.5,
                    fill: 'rgba(128,128,128,0.18)'
                }));

                var totalH = hc.total || 0;
                if (totalH > 0) {
                    var segs = [
                        { k: 'ok', v: hc.up || 0 },
                        { k: 'warning', v: hc.unreachable || 0 },
                        { k: 'critical', v: hc.down || 0 },
                        { k: 'pending', v: hc.pending || 0 }
                    ];
                    var cursorX = barX;
                    for (var s = 0; s < segs.length; s++) {
                        if (segs[s].v <= 0) { continue; }
                        var w = (segs[s].v / totalH) * barW;
                        g.appendChild(createSvgEl('rect', {
                            x: cursorX,
                            y: barY,
                            width: Math.max(2, w),
                            height: barH,
                            rx: 2,
                            fill: STATUS_COLORS[segs[s].k]
                        }));
                        cursorX += w;
                    }
                }

                // Related cluster note
                if ((cl.related_count || 0) > 0) {
                    g.appendChild(createSvgEl('text', {
                        x: 16,
                        y: 96,
                        'class': 'ac-svg-node-sub'
                    }, 'Linked to ' + cl.related_count + (cl.related_count === 1 ? ' cluster' : ' clusters')));
                }

                (function (clusterId) {
                    g.addEventListener('click', function (ev) {
                        ev.stopPropagation();
                        self.selectCluster(clusterId, false);
                    });
                })(cl.id);

                nodeLayer.appendChild(g);
            }
            this.viewportG.appendChild(nodeLayer);

            this.applyTransform();
        },

        applyTransform: function () {
            if (this.viewportG) {
                this.viewportG.setAttribute(
                    'transform',
                    'translate(' + this.panX.toFixed(1) + ',' + this.panY.toFixed(1) + ') scale(' + this.scale.toFixed(3) + ')'
                );
            }
        },

        fitToView: function () {
            var keys = Object.keys(this.positions);
            var rect = this.canvasEl.getBoundingClientRect();
            var w = rect.width || 800;
            var h = rect.height || 520;

            if (keys.length === 0) {
                this.panX = w / 2;
                this.panY = h / 2;
                this.scale = 1;
                this.applyTransform();
                return;
            }

            var minX = Infinity, maxX = -Infinity, minY = Infinity, maxY = -Infinity;
            for (var i = 0; i < keys.length; i++) {
                var p = this.positions[keys[i]];
                minX = Math.min(minX, p.x - NODE_W / 2);
                maxX = Math.max(maxX, p.x + NODE_W / 2);
                minY = Math.min(minY, p.y - NODE_H / 2);
                maxY = Math.max(maxY, p.y + NODE_H / 2);
            }

            var pad = 64;
            var contentW = Math.max(100, (maxX - minX) + pad * 2);
            var contentH = Math.max(100, (maxY - minY) + pad * 2);
            this.scale = Math.max(0.3, Math.min(1.25, Math.min(w / contentW, h / contentH)));
            var midX = (minX + maxX) / 2;
            var midY = (minY + maxY) / 2;
            this.panX = w / 2 - midX * this.scale;
            this.panY = h / 2 - midY * this.scale;
            this.hasFittedOnce = true;
            this.applyTransform();
        },

        centerOnCluster: function (clusterId) {
            var p = this.positions[clusterId];
            if (!p) {
                return;
            }
            var rect = this.canvasEl.getBoundingClientRect();
            var w = rect.width || 800;
            var h = rect.height || 520;
            this.scale = Math.max(0.85, Math.min(1.15, this.scale));
            this.panX = w / 2 - p.x * this.scale;
            this.panY = h / 2 - p.y * this.scale;
            this.applyTransform();
        },

        zoomBy: function (factor) {
            var rect = this.canvasEl.getBoundingClientRect();
            this.zoomAt((rect.width || 800) / 2, (rect.height || 520) / 2, factor);
        },

        zoomAt: function (cx, cy, factor) {
            var next = Math.max(0.25, Math.min(2.5, this.scale * factor));
            var ratio = next / this.scale;
            this.panX = cx - (cx - this.panX) * ratio;
            this.panY = cy - (cy - this.panY) * ratio;
            this.scale = next;
            this.applyTransform();
        },

        selectCluster: function (clusterId, shouldCenter) {
            this.selectedClusterId = clusterId;
            this.selectedLink = null;
            this.selectedLinkKey = null;
            this.inspectorProblemsOnly = false;
            this.inspectorPage = 1;
            this.render();
            if (shouldCenter) {
                this.centerOnCluster(clusterId);
            }
            this.openClusterInspector(clusterId);
        },

        selectLink: function (linkObj, linkKey) {
            this.selectedLinkKey = linkKey;
            this.selectedLink = linkObj;
            this.selectedClusterId = null;
            this.inspectorPage = 1;
            this.render();
            this.openLinkInspector(linkObj);
        },

        clearSelection: function () {
            if (!this.selectedClusterId && !this.selectedLinkKey) {
                return;
            }
            this.selectedClusterId = null;
            this.selectedLink = null;
            this.selectedLinkKey = null;
            this.inspectorReqSeq++;
            if (this.inspectorEl) {
                this.inspectorEl.classList.add('ac-inspector-hidden');
                clearEl(this.inspectorEl);
            }
            this.render();
        },

        findCluster: function (clusterId) {
            var list = this.dataset.clusters || [];
            for (var i = 0; i < list.length; i++) {
                if (list[i].id === clusterId) {
                    return list[i];
                }
            }
            return null;
        },

        openClusterInspector: function (clusterId) {
            var self = this;
            var cl = this.findCluster(clusterId);
            if (!cl || !this.inspectorEl) {
                return;
            }

            clearEl(this.inspectorEl);
            this.inspectorEl.classList.remove('ac-inspector-hidden');

            var head = createEl('div', 'ac-inspector-head');
            head.appendChild(createEl('h3', 'ac-inspector-title', cl.id));
            var closeBtn = createEl('button', 'ac-inspector-close', '\u00d7');
            closeBtn.type = 'button';
            closeBtn.setAttribute('aria-label', 'Close inspector');
            closeBtn.addEventListener('click', function () { self.clearSelection(); });
            head.appendChild(closeBtn);
            this.inspectorEl.appendChild(head);

            var body = createEl('div', 'ac-inspector-body');

            // Top badges & detail button
            var actions = createEl('div', 'ac-inspector-actions');
            var st = safeStatus(cl.status);
            actions.appendChild(createEl('span', 'ac-badge ac-badge-' + st, st.toUpperCase()));

            var detailLink = createEl('a', 'ac-action-btn', 'Open Full Detail');
            detailLink.href = safeSameOriginUrl(this.clusterUrl, { id: cl.id });
            detailLink.setAttribute('data-base-target', '_next');
            actions.appendChild(detailLink);

            var focusBtn = createEl('button', 'ac-action-btn', 'Center');
            focusBtn.type = 'button';
            focusBtn.addEventListener('click', function () { self.centerOnCluster(cl.id); });
            actions.appendChild(focusBtn);
            body.appendChild(actions);

            // Compact summary metrics
            var hc = cl.host_counts || {};
            var sumLine = (hc.total || 0) + ' hosts (' + (hc.up || 0) + ' UP';
            if ((hc.down || 0) > 0) { sumLine += ', ' + hc.down + ' DOWN'; }
            if ((hc.unreachable || 0) > 0) { sumLine += ', ' + hc.unreachable + ' UNREACH'; }
            if ((hc.multi_app || 0) > 0) { sumLine += ', ' + hc.multi_app + ' multi-app'; }
            sumLine += ')';
            body.appendChild(createEl('div', 'ac-inspector-summary', sumLine));

            // Related clusters chips
            if (Array.isArray(cl.related_clusters) && cl.related_clusters.length > 0) {
                var relBox = createEl('div');
                relBox.appendChild(createEl('div', 'ac-related-label', 'Connected clusters (shared hosts):'));
                var chips = createEl('div', 'ac-related-chips');
                for (var r = 0; r < cl.related_clusters.length; r++) {
                    (function (rel) {
                        var chip = createEl('button', 'ac-related-chip ac-chip-btn', rel.id + ' (' + rel.shared_count + ')');
                        chip.type = 'button';
                        chip.addEventListener('click', function () {
                            self.selectCluster(rel.id, true);
                        });
                        chips.appendChild(chip);
                    })(cl.related_clusters[r]);
                }
                relBox.appendChild(chips);
                body.appendChild(relBox);
            }

            // Lazy drilldown header + Problems Only toggle
            var hostsHead = createEl('div', 'ac-inspector-hosts-head');
            var hostsLabel = createEl('div', 'ac-related-label', 'Member hosts (' + (hc.total || 0) + '):');
            hostsHead.appendChild(hostsLabel);

            var probToggle = createEl(
                'button',
                'ac-filter-pill' + (this.inspectorProblemsOnly ? ' ac-filter-pill-active' : ''),
                this.inspectorProblemsOnly ? 'Showing Problems' : 'Problems Only'
            );
            probToggle.type = 'button';
            probToggle.addEventListener('click', function () {
                self.inspectorProblemsOnly = !self.inspectorProblemsOnly;
                self.inspectorPage = 1;
                self.openClusterInspector(clusterId);
            });
            hostsHead.appendChild(probToggle);
            body.appendChild(hostsHead);

            var hostListContainer = createEl('div', 'ac-inspector-host-list');
            hostListContainer.appendChild(createEl('div', 'ac-inspector-loading', 'Loading hosts\u2026'));
            body.appendChild(hostListContainer);

            this.inspectorEl.appendChild(body);
            this.loadClusterHostsIntoInspector(clusterId, hostListContainer, hostsLabel);
        },

        loadClusterHostsIntoInspector: function (clusterId, containerEl, labelEl) {
            var self = this;
            var reqId = ++this.inspectorReqSeq;
            var params = {
                id: clusterId,
                page: this.inspectorPage,
                limit: INSPECTOR_PAGE_SIZE
            };
            if (this.inspectorProblemsOnly) {
                params.problems = '1';
            }

            var url = safeSameOriginUrl(this.clusterDataUrl, params);
            if (url === '#') {
                clearEl(containerEl);
                containerEl.appendChild(createEl('div', 'ac-inspector-empty', 'Unable to load hosts.'));
                return;
            }

            fetchJson(url)
                .then(function (payload) {
                    if (self.isDestroyed || reqId !== self.inspectorReqSeq) {
                        return;
                    }
                    clearEl(containerEl);
                    if (!payload || !payload.ok || !payload.data || !payload.data.cluster) {
                        containerEl.appendChild(createEl('div', 'ac-inspector-empty', 'Unable to load hosts for this cluster.'));
                        return;
                    }

                    var hosts = payload.data.cluster.hosts || [];
                    var pg = payload.data.pagination || {};
                    var totalItems = pg.total_items !== undefined ? pg.total_items : hosts.length;

                    if (labelEl) {
                        labelEl.textContent = (self.inspectorProblemsOnly ? 'Problem hosts (' : 'Member hosts (') + totalItems + '):';
                    }

                    if (hosts.length === 0) {
                        containerEl.appendChild(createEl(
                            'div',
                            'ac-inspector-empty',
                            self.inspectorProblemsOnly
                                ? 'All hosts and services in this cluster are healthy.'
                                : 'No hosts found in this cluster.'
                        ));
                        return;
                    }

                    for (var i = 0; i < hosts.length; i++) {
                        containerEl.appendChild(self.buildInspectorHostCard(hosts[i]));
                    }

                    if ((pg.total_pages || 1) > 1) {
                        containerEl.appendChild(self.buildInspectorPager(pg, function (nextPage) {
                            self.inspectorPage = nextPage;
                            clearEl(containerEl);
                            containerEl.appendChild(createEl('div', 'ac-inspector-loading', 'Loading hosts\u2026'));
                            self.loadClusterHostsIntoInspector(clusterId, containerEl, labelEl);
                        }));
                    }
                })
                .catch(function () {
                    if (self.isDestroyed || reqId !== self.inspectorReqSeq) {
                        return;
                    }
                    clearEl(containerEl);
                    containerEl.appendChild(createEl('div', 'ac-inspector-empty', 'Error loading hosts.'));
                });
        },

        openLinkInspector: function (linkObj) {
            var self = this;
            if (!linkObj || !this.inspectorEl) {
                return;
            }

            clearEl(this.inspectorEl);
            this.inspectorEl.classList.remove('ac-inspector-hidden');

            var head = createEl('div', 'ac-inspector-head');
            head.appendChild(createEl('h3', 'ac-inspector-title', linkObj.source + ' \u2194 ' + linkObj.target));
            var closeBtn = createEl('button', 'ac-inspector-close', '\u00d7');
            closeBtn.type = 'button';
            closeBtn.addEventListener('click', function () { self.clearSelection(); });
            head.appendChild(closeBtn);
            this.inspectorEl.appendChild(head);

            var body = createEl('div', 'ac-inspector-body');

            var nav = createEl('div', 'ac-inspector-actions');
            var btnA = createEl('button', 'ac-action-btn', 'Inspect ' + linkObj.source);
            btnA.type = 'button';
            btnA.addEventListener('click', function () { self.selectCluster(linkObj.source, true); });
            var btnB = createEl('button', 'ac-action-btn', 'Inspect ' + linkObj.target);
            btnB.type = 'button';
            btnB.addEventListener('click', function () { self.selectCluster(linkObj.target, true); });
            nav.appendChild(btnA);
            nav.appendChild(btnB);
            body.appendChild(nav);

            var labelEl = createEl(
                'div',
                'ac-related-label',
                'Shared multi-app hosts (' + (linkObj.shared_count || 0) + '):'
            );
            body.appendChild(labelEl);

            var hostListContainer = createEl('div', 'ac-inspector-host-list');
            hostListContainer.appendChild(createEl('div', 'ac-inspector-loading', 'Loading shared hosts\u2026'));
            body.appendChild(hostListContainer);

            this.inspectorEl.appendChild(body);
            this.loadLinkHostsIntoInspector(linkObj, hostListContainer, labelEl);
        },

        loadLinkHostsIntoInspector: function (linkObj, containerEl, labelEl) {
            var self = this;
            var reqId = ++this.inspectorReqSeq;
            var url = safeSameOriginUrl(this.linkDataUrl, {
                source: linkObj.source,
                target: linkObj.target,
                page: this.inspectorPage,
                limit: INSPECTOR_PAGE_SIZE
            });
            if (url === '#') {
                clearEl(containerEl);
                containerEl.appendChild(createEl('div', 'ac-inspector-empty', 'Unable to load shared hosts.'));
                return;
            }

            fetchJson(url)
                .then(function (payload) {
                    if (self.isDestroyed || reqId !== self.inspectorReqSeq) {
                        return;
                    }
                    clearEl(containerEl);
                    if (!payload || !payload.ok || !payload.data) {
                        containerEl.appendChild(createEl('div', 'ac-inspector-empty', 'No shared hosts found.'));
                        return;
                    }

                    var hosts = payload.data.hosts || [];
                    var pg = payload.data.pagination || {};
                    if (labelEl) {
                        labelEl.textContent = 'Shared multi-app hosts (' + (pg.total_items !== undefined ? pg.total_items : hosts.length) + '):';
                    }

                    if (hosts.length === 0) {
                        containerEl.appendChild(createEl('div', 'ac-inspector-empty', 'No shared hosts found.'));
                        return;
                    }

                    for (var s = 0; s < hosts.length; s++) {
                        containerEl.appendChild(self.buildInspectorHostCard(hosts[s]));
                    }

                    if ((pg.total_pages || 1) > 1) {
                        containerEl.appendChild(self.buildInspectorPager(pg, function (nextPage) {
                            self.inspectorPage = nextPage;
                            clearEl(containerEl);
                            containerEl.appendChild(createEl('div', 'ac-inspector-loading', 'Loading shared hosts\u2026'));
                            self.loadLinkHostsIntoInspector(linkObj, containerEl, labelEl);
                        }));
                    }
                })
                .catch(function () {
                    if (self.isDestroyed || reqId !== self.inspectorReqSeq) {
                        return;
                    }
                    clearEl(containerEl);
                    containerEl.appendChild(createEl('div', 'ac-inspector-empty', 'Error loading shared hosts.'));
                });
        },

        buildInspectorPager: function (pg, onPageChange) {
            var pager = createEl('div', 'ac-inspector-pager');
            var page = pg.page || 1;
            var totalPages = pg.total_pages || 1;

            var prevBtn = createEl('button', 'ac-action-btn', '\u2039 Prev');
            prevBtn.type = 'button';
            prevBtn.disabled = page <= 1;
            prevBtn.addEventListener('click', function () {
                if (page > 1) {
                    onPageChange(page - 1);
                }
            });

            var info = createEl('span', 'ac-inspector-pager-info', 'Page ' + page + ' / ' + totalPages);

            var nextBtn = createEl('button', 'ac-action-btn', 'Next \u203a');
            nextBtn.type = 'button';
            nextBtn.disabled = page >= totalPages;
            nextBtn.addEventListener('click', function () {
                if (page < totalPages) {
                    onPageChange(page + 1);
                }
            });

            pager.appendChild(prevBtn);
            pager.appendChild(info);
            pager.appendChild(nextBtn);
            return pager;
        },

        buildInspectorHostCard: function (h) {
            var self = this;
            var card = createEl('div', 'ac-inspector-host');
            var eff = safeStatus(h.effective_status);

            var top = createEl('div', 'ac-inspector-host-top');
            top.appendChild(createEl('span', 'ac-dot ac-dot-' + eff));

            var hostLink = createEl('a', 'ac-inspector-host-name', h.display_name || h.name);
            hostLink.href = safeSameOriginUrl(this.hostUrl, { name: h.name });
            hostLink.setAttribute('data-base-target', '_next');
            top.appendChild(hostLink);

            top.appendChild(createEl('span', 'ac-badge ac-badge-' + eff, h.state_label || eff.toUpperCase()));
            card.appendChild(top);

            if (h.output) {
                card.appendChild(createEl('div', 'ac-inspector-host-output', truncate(h.output, 140)));
            }

            var svc = h.services || {};
            if ((svc.total || 0) > 0) {
                var svcLink = createEl(
                    'a',
                    'ac-host-svc-link',
                    svc.total + ' services (' + (svc.ok || 0) + ' OK, ' + (svc.warning || 0) + ' WARN, ' + (svc.critical || 0) + ' CRIT)'
                );
                svcLink.href = safeSameOriginUrl(this.servicesUrl, { 'host.name': h.name });
                svcLink.setAttribute('data-base-target', '_next');
                card.appendChild(svcLink);
            }

            if (Array.isArray(h.appids) && h.appids.length > 1) {
                var chips = createEl('div', 'ac-related-chips');
                for (var a = 0; a < h.appids.length; a++) {
                    (function (aid) {
                        var chip = createEl('button', 'ac-related-chip ac-chip-btn', aid);
                        chip.type = 'button';
                        chip.addEventListener('click', function () {
                            self.selectCluster(aid, true);
                        });
                        chips.appendChild(chip);
                    })(h.appids[a]);
                }
                card.appendChild(chips);
            }

            return card;
        },

        startPolling: function () {
            var self = this;
            this.pollTimer = window.setInterval(function () {
                if (self.isDestroyed || !document.body.contains(self.rootEl)) {
                    self.destroy();
                    return;
                }
                self.fetchLiveData(false);
            }, this.refreshSeconds * 1000);
        },

        fetchLiveData: function (refreshInspector) {
            var self = this;
            if (!this.dataUrl || this.isFetching) {
                return;
            }
            var url = safeSameOriginUrl(this.dataUrl);
            if (url === '#') {
                return;
            }
            this.isFetching = true;
            fetchJson(url)
                .then(function (payload) {
                    if (!self.isDestroyed && payload && payload.ok && payload.data) {
                        self.dataset = payload.data;
                        self.render();
                        if (refreshInspector && self.inspectorEl && !self.inspectorEl.classList.contains('ac-inspector-hidden')) {
                            if (self.selectedClusterId) {
                                self.openClusterInspector(self.selectedClusterId);
                            } else if (self.selectedLink) {
                                self.openLinkInspector(self.selectedLink);
                            }
                        }
                    }
                })
                .catch(function () { /* ignore transient network errors */ })
                .finally(function () {
                    self.isFetching = false;
                });
        },

        destroy: function () {
            this.isDestroyed = true;
            this.inspectorReqSeq++;
            if (this.pollTimer) {
                window.clearInterval(this.pollTimer);
                this.pollTimer = null;
            }
            if (this.searchTimer) {
                window.clearTimeout(this.searchTimer);
                this.searchTimer = null;
            }
            window.removeEventListener('mousemove', this._onMouseMove);
            window.removeEventListener('mouseup', this._onMouseUp);
        }
    };

    /**
     * Icinga Web 2 Module Entry Point
     */
    var Appclusters = function (module) {
        this.module = module;
        this.instances = [];
        this.initialize();
    };

    Appclusters.prototype = {
        initialize: function () {
            this.module.on('rendered', this.onRendered.bind(this));
            this.mountInContainer(document);
        },

        onRendered: function (event) {
            var container = event && event.currentTarget ? event.currentTarget : document;
            this.cleanupDetached();
            this.mountInContainer(container);
        },

        mountInContainer: function (container) {
            var roots = container.querySelectorAll ? container.querySelectorAll('[data-ac-map-root]') : [];
            for (var i = 0; i < roots.length; i++) {
                var root = roots[i];
                if (root.getAttribute('data-ac-mounted') === '1') {
                    continue;
                }
                if (!root.querySelector('[data-ac-svg]')) {
                    continue;
                }
                root.setAttribute('data-ac-mounted', '1');
                this.instances.push(new ClusterMapView(root));
            }
        },

        cleanupDetached: function () {
            var alive = [];
            for (var i = 0; i < this.instances.length; i++) {
                var inst = this.instances[i];
                if (!inst.isDestroyed && document.body.contains(inst.rootEl)) {
                    alive.push(inst);
                } else if (!inst.isDestroyed) {
                    inst.destroy();
                }
            }
            this.instances = alive;
        }
    };

    Icinga.availableModules.appclusters = Appclusters;

})(Icinga, jQuery);
