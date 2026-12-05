/**
 * Interactive Side-View Basketball Hoop File Uploader (POV Samping Jarak Menengah-Jauh)
 * Konsep: Pilih file -> kartu muncul di sisi kiri lapangan -> tarik & lempar ke ring di sisi kanan.
 */
(function (window) {
    'use strict';

    const EXTENSION_PALETTES = {
        XLSX: { bg: '#10B981', text: '#FFFFFF' },
        XLS: { bg: '#059669', text: '#FFFFFF' },
        XLSM: { bg: '#0D9488', text: '#FFFFFF' },
        CSV: { bg: '#0284C7', text: '#FFFFFF' },
    };

    function getExtension(filename) {
        const parts = String(filename || '').split('.');
        if (parts.length < 2) return 'XLSX';
        return parts.pop().toUpperCase().slice(0, 5) || 'XLSX';
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    class SoundEffects {
        constructor() {
            this.enabled = true;
            this.ctx = null;
        }

        ensureContext() {
            if (!this.enabled) return null;
            if (!this.ctx) {
                const AudioCtx = window.AudioContext || window.webkitAudioContext;
                if (AudioCtx) {
                    this.ctx = new AudioCtx();
                }
            }
            if (this.ctx && this.ctx.state === 'suspended') {
                this.ctx.resume().catch(() => {});
            }
            return this.ctx;
        }

        playLaunch() {
            const ctx = this.ensureContext();
            if (!ctx) return;
            const now = ctx.currentTime;
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(180, now);
            osc.frequency.exponentialRampToValueAtTime(340, now + 0.09);
            gain.gain.setValueAtTime(0.06, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.11);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now);
            osc.stop(now + 0.12);
        }

        playRimBounce() {
            const ctx = this.ensureContext();
            if (!ctx) return;
            const now = ctx.currentTime;
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(240, now);
            osc.frequency.exponentialRampToValueAtTime(105, now + 0.08);
            gain.gain.setValueAtTime(0.08, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.09);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start(now);
            osc.stop(now + 0.1);
        }

        playSwish() {
            const ctx = this.ensureContext();
            if (!ctx) return;
            const now = ctx.currentTime;

            const bufferSize = Math.floor(ctx.sampleRate * 0.22);
            const buffer = ctx.createBuffer(1, bufferSize, ctx.sampleRate);
            const data = buffer.getChannelData(0);
            for (let i = 0; i < bufferSize; i++) {
                data[i] = (Math.random() * 2 - 1) * Math.exp(-i / (bufferSize * 0.35));
            }

            const noise = ctx.createBufferSource();
            noise.buffer = buffer;

            const filter = ctx.createBiquadFilter();
            filter.type = 'bandpass';
            filter.frequency.setValueAtTime(1800, now);
            filter.frequency.exponentialRampToValueAtTime(750, now + 0.2);
            filter.Q.value = 1.4;

            const gain = ctx.createGain();
            gain.gain.setValueAtTime(0.16, now);
            gain.gain.exponentialRampToValueAtTime(0.001, now + 0.22);

            noise.connect(filter);
            filter.connect(gain);
            gain.connect(ctx.destination);
            noise.start(now);

            const osc = ctx.createOscillator();
            const oscGain = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(587.33, now + 0.03);
            osc.frequency.setValueAtTime(880, now + 0.11);
            oscGain.gain.setValueAtTime(0.06, now + 0.03);
            oscGain.gain.exponentialRampToValueAtTime(0.001, now + 0.28);
            osc.connect(oscGain);
            oscGain.connect(ctx.destination);
            osc.start(now + 0.03);
            osc.stop(now + 0.3);
        }
    }

    window.createSideHoopUploader = function (config) {
        const stageEl = document.getElementById('hoop-stage');
        const rimEl = document.getElementById('hoop-side-rim');
        const backboardEl = document.getElementById('hoop-side-backboard');
        const netSvgEl = document.getElementById('hoop-side-net-svg');
        const trajectorySvgEl = document.getElementById('hoop-trajectory-svg');
        const particlesLayerEl = document.getElementById('hoop-particles-layer');
        const benchAreaEl = document.getElementById('hoop-bench-area');
        const soundToggleEl = document.getElementById('hoop-sound-toggle');

        if (!stageEl || !rimEl || !backboardEl || !netSvgEl) {
            return null;
        }

        const sfx = new SoundEffects();
        const GRAVITY = 900;
        const MAX_PULL_DISTANCE = 190;
        const MIN_LAUNCH_PULL = 16;

        let stagedCards = [];
        let scoredFiles = [];
        let flyingProjectiles = [];
        let particles = [];
        let rafId = null;
        let lastTime = performance.now();

        const netSpring = { dx: 0, dy: 0, vx: 0, vy: 0 };

        function getLaunchPower() {
            const w = stageEl.clientWidth || 860;
            const factor = Math.max(0.82, Math.min(1.32, w / 860));
            return 9.05 * factor;
        }

        function getMetrics() {
            const stageRect = stageEl.getBoundingClientRect();
            const rimRect = rimEl.getBoundingClientRect();
            const boardRect = backboardEl.getBoundingClientRect();

            return {
                stageWidth: stageRect.width || 760,
                stageHeight: stageRect.height || 340,
                rimLeft: rimRect.left - stageRect.left,
                rimRight: rimRect.right - stageRect.left,
                rimCenterX: rimRect.left - stageRect.left + rimRect.width / 2,
                rimY: rimRect.top - stageRect.top + rimRect.height / 2,
                rimWidth: rimRect.width,
                boardLeft: boardRect.left - stageRect.left,
                boardRight: boardRect.right - stageRect.left,
                boardTop: boardRect.top - stageRect.top,
                boardBottom: boardRect.bottom - stageRect.top,
                courtFloorY: (stageRect.height || 340) - 44,
            };
        }

        function renderNet(dx = 0, dy = 0) {
            // Side-view viewBox 0..64 x 0..56
            const topLeft = 4;
            const topRight = 60;
            const botLeft = 16 + dx * 1.1;
            const botRight = 48 + dx * 1.1;
            const botY = 44 + dy;
            const midY = 23 + dy * 0.55;
            const cols = 5;
            const paths = [];

            for (let i = 0; i <= cols; i++) {
                const t = i / cols;
                const xTop = topLeft + (topRight - topLeft) * t;
                const xBot = botLeft + (botRight - botLeft) * t;
                const ctrlX = (xTop + xBot) / 2 + dx * 0.45;
                const ctrlY = (2 + botY) / 2 + dy * 0.35;
                paths.push(`<path d="M ${xTop.toFixed(1)} 2 Q ${ctrlX.toFixed(1)} ${ctrlY.toFixed(1)} ${xBot.toFixed(1)} ${botY.toFixed(1)}" />`);
            }

            for (let i = 0; i < cols; i++) {
                const t1 = i / cols;
                const t2 = (i + 1) / cols;
                const x1Top = topLeft + (topRight - topLeft) * t1;
                const x2Top = topLeft + (topRight - topLeft) * t2;
                const x1Bot = botLeft + (botRight - botLeft) * t1;
                const x2Bot = botLeft + (botRight - botLeft) * t2;
                const x1Mid = (x1Top + x1Bot) / 2 + dx * 0.45;
                const x2Mid = (x2Top + x2Bot) / 2 + dx * 0.45;
                paths.push(`<path d="M ${x1Top.toFixed(1)} 2 L ${x2Mid.toFixed(1)} ${midY.toFixed(1)} L ${x1Bot.toFixed(1)} ${botY.toFixed(1)}" />`);
                paths.push(`<path d="M ${x2Top.toFixed(1)} 2 L ${x1Mid.toFixed(1)} ${midY.toFixed(1)} L ${x2Bot.toFixed(1)} ${botY.toFixed(1)}" />`);
            }

            netSvgEl.innerHTML = `<g fill="none" stroke="#94A3B8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">${paths.join('')}</g>`;
        }

        function setRimHighlight(active) {
            if (active) {
                rimEl.classList.add('ring-4', 'ring-amber-300/60', 'scale-105');
            } else {
                rimEl.classList.remove('ring-4', 'ring-amber-300/60', 'scale-105');
            }
        }

        function flashBackboard() {
            backboardEl.classList.add('bg-amber-300', 'border-amber-500');
            backboardEl.classList.remove('bg-white', 'border-slate-400');
            setTimeout(() => {
                backboardEl.classList.remove('bg-amber-300', 'border-amber-500');
                backboardEl.classList.add('bg-white', 'border-slate-400');
            }, 220);
        }

        function triggerNetSwish(vx, vy) {
            netSpring.vx += Math.max(-160, Math.min(200, vx * 0.28));
            netSpring.vy += Math.max(95, Math.min(240, vy * 0.28));
            ensureLoop();
        }

        function spawnConfetti(x, y) {
            const colors = ['#ca8a04', '#f97316', '#10b981', '#eab308', '#3b82f6'];
            for (let i = 0; i < 18; i++) {
                const angle = -Math.PI + Math.random() * Math.PI * 2;
                const speed = 80 + Math.random() * 190;
                const el = document.createElement('div');
                el.className = 'pointer-events-none absolute rounded-full';
                const size = 4 + Math.random() * 4;
                el.style.width = `${size}px`;
                el.style.height = `${size}px`;
                el.style.backgroundColor = colors[i % colors.length];
                particlesLayerEl.appendChild(el);

                particles.push({
                    el,
                    x,
                    y,
                    vx: Math.cos(angle) * speed,
                    vy: Math.sin(angle) * speed - 65,
                    life: 0,
                    maxLife: 0.55 + Math.random() * 0.25,
                });
            }
            ensureLoop();
        }

        function renderTrajectoryDots(startX, startY, vx, vy) {
            const metrics = getMetrics();
            trajectorySvgEl.setAttribute('viewBox', `0 0 ${metrics.stageWidth} ${metrics.stageHeight}`);

            let willScoreOrNear = false;
            const dots = [];

            // Gambar tali ketapel halus dari titik awal jika sedang ditarik mundur
            if (typeof window.__hoopDragAnchor === 'object' && window.__hoopDragAnchor) {
                const a = window.__hoopDragAnchor;
                dots.push(`<line x1="${a.x.toFixed(1)}" y1="${a.y.toFixed(1)}" x2="${startX.toFixed(1)}" y2="${startY.toFixed(1)}" stroke="#ca8a04" stroke-width="2" stroke-dasharray="4 4" stroke-opacity="0.45" />`);
            }

            const steps = 30;
            const stepDt = 0.036;
            let prevPy = startY;

            for (let i = 1; i <= steps; i++) {
                const t = i * stepDt;
                const px = startX + vx * t;
                const py = startY + vy * t + 0.5 * GRAVITY * t * t;

                if (py > metrics.stageHeight + 20 || px < -20 || px > metrics.stageWidth + 20) break;

                if (
                    prevPy <= metrics.rimY + 10 &&
                    py >= metrics.rimY - 12 &&
                    px >= metrics.rimLeft - 8 &&
                    px <= metrics.boardRight + 10
                ) {
                    willScoreOrNear = true;
                }
                prevPy = py;

                const progress = i / steps;
                const opacity = Math.max(0.14, 0.88 * (1 - progress * 0.72));
                const radius = Math.max(2.1, 4.2 - progress * 1.9);
                const dotColor = willScoreOrNear ? '#10b981' : '#ca8a04';
                dots.push(`<circle cx="${px.toFixed(1)}" cy="${py.toFixed(1)}" r="${radius.toFixed(1)}" fill="${dotColor}" fill-opacity="${opacity.toFixed(2)}" />`);
            }

            trajectorySvgEl.innerHTML = dots.join('');
            setRimHighlight(willScoreOrNear);
        }

        function clearTrajectoryDots() {
            window.__hoopDragAnchor = null;
            trajectorySvgEl.innerHTML = '';
            setRimHighlight(false);
        }

        function createFileCardMarkup(filename, ext, sizeBytes, showHint = true) {
            const palette = EXTENSION_PALETTES[ext] || { bg: '#475569', text: '#FFFFFF' };
            const mbText = sizeBytes ? `${(sizeBytes / (1024 * 1024)).toFixed(2)} MB` : '';
            return `
                <div class="pointer-events-none relative flex flex-col items-center select-none">
                    <div class="relative flex h-[54px] w-[46px] items-center justify-center rounded-xl border border-[#e9e5d6] bg-white shadow-[0_6px_16px_rgba(15,23,42,0.12)] transition-transform duration-150 group-hover:-translate-y-0.5">
                        <div class="absolute top-0 right-0 h-3 w-3 rounded-bl-md border-b border-l border-slate-200 bg-slate-50"></div>
                        <div class="flex flex-col items-center gap-0.5 pt-1">
                            <div class="h-0.5 w-4 rounded-full bg-slate-200"></div>
                            <div class="h-0.5 w-5 rounded-full bg-slate-200"></div>
                            <span class="mt-0.5 rounded px-1.5 py-0.5 text-[8px] font-black tracking-wider" style="background-color:${palette.bg};color:${palette.text}">${escapeHtml(ext)}</span>
                        </div>
                    </div>
                    <span class="mt-1 max-w-[96px] truncate rounded bg-white/85 px-1.5 py-0.5 text-[10px] font-bold text-slate-700 shadow-2xs">${escapeHtml(filename)}</span>
                    ${mbText ? `<span class="text-[9px] font-mono text-slate-400">${mbText}</span>` : ''}
                    ${showHint ? '<span class="mt-0.5 rounded bg-amber-100/95 px-1.5 py-0.5 text-[9px] font-bold text-amber-800 shadow-2xs">Tarik &amp; Lempar</span>' : ''}
                </div>
            `;
        }

        function layoutStagedCards() {
            const metrics = getMetrics();
            const count = stagedCards.length;
            const baseY = Math.max(150, metrics.courtFloorY - 82);
            const maxSpan = Math.max(110, metrics.stageWidth * 0.24);
            const leftStart = Math.min(132, Math.max(88, metrics.stageWidth * 0.14));
            const spacing = count > 1 ? Math.min(82, maxSpan / (count - 1)) : 0;

            stagedCards.forEach((card, index) => {
                if (card.isDragging || card.isFlying) return;
                const targetX = leftStart + index * spacing;
                const targetY = baseY - (index % 2 === 1 ? 14 : 0);

                card.anchorX = targetX;
                card.anchorY = targetY;
                card.x = targetX;
                card.y = targetY;
                card.el.style.transform = `translate3d(${card.x - 48}px, ${card.y - 36}px, 0) rotate(0deg) scale(1)`;
            });

            if (benchAreaEl) {
                benchAreaEl.classList.toggle('hidden', count > 0 || scoredFiles.length > 0);
            }
            if (typeof config.onStateChange === 'function') {
                config.onStateChange({
                    staged: stagedCards.map(c => c.file),
                    scored: scoredFiles.slice(),
                });
            }
        }

        function removeStagedCard(cardObj) {
            const idx = stagedCards.indexOf(cardObj);
            if (idx !== -1) stagedCards.splice(idx, 1);
            if (cardObj.el && cardObj.el.parentNode) {
                cardObj.el.parentNode.removeChild(cardObj.el);
            }
            layoutStagedCards();
        }

        function animateQuickShot(cardObj) {
            const metrics = getMetrics();
            removeStagedCard(cardObj);

            const ext = getExtension(cardObj.file.name);
            const ghostEl = document.createElement('div');
            ghostEl.className = 'pointer-events-none absolute top-0 left-0 z-30 w-[96px]';
            ghostEl.innerHTML = createFileCardMarkup(cardObj.file.name, ext, cardObj.file.size, false);
            stageEl.appendChild(ghostEl);

            // Hitung kecepatan parabolik akurat dari posisi shooter ke pusat ring kanan
            const startX = cardObj.x;
            const startY = cardObj.y;
            const flightTime = 0.82;
            const vx = (metrics.rimCenterX - startX) / flightTime;
            const vy = (metrics.rimY - 12 - startY - 0.5 * GRAVITY * flightTime * flightTime) / flightTime;

            sfx.playLaunch();
            flyingProjectiles.push({
                card: { file: cardObj.file, el: ghostEl, isFlying: true },
                x: startX,
                y: startY,
                vx,
                vy,
                rotation: 0,
                omega: 240,
                scored: false,
                scoringProgress: 0,
                bouncedFloor: false,
                isQuickShot: true,
            });
            ensureLoop();
        }

        function computeThrowVector(dx, dy, flickVx, flickVy) {
            const dist = Math.hypot(dx, dy);
            const launchPower = getLaunchPower();

            // Mode 1: Ketapel / Slingshot (tarik ke kiri atau ke bawah)
            if (dx <= -10 || (dy >= 16 && dx <= 24)) {
                if (dist < MIN_LAUNCH_PULL) return null;
                let vx = -dx * launchPower;
                let vy = -dy * launchPower;
                if (dx <= -16 && vy > -260) {
                    vy = Math.min(vy, -320);
                }
                if (dy >= 16 && vx < 180) {
                    vx = Math.max(vx, 220);
                }
                return { vx, vy };
            }

            // Mode 2: Lempar / Ayun langsung ke kanan-atas menuju ring
            if (dx > 20 || flickVx > 150) {
                const vx = Math.max(580, Math.min(1150, dx * 4.8 + Math.max(0, flickVx * 0.65)));
                const vy = Math.max(-920, Math.min(-420, dy * 2.6 + Math.min(0, flickVy * 0.52) - 380));
                return { vx, vy };
            }

            return null;
        }

        function attachDragHandlers(card) {
            let startPointerX = 0;
            let startPointerY = 0;
            let activePointerId = null;
            let pointerHistory = [];

            const getFlickVelocity = () => {
                if (pointerHistory.length < 2) return { vx: 0, vy: 0 };
                const latest = pointerHistory[pointerHistory.length - 1];
                let ref = pointerHistory[0];
                for (let i = pointerHistory.length - 2; i >= 0; i--) {
                    if (latest.t - pointerHistory[i].t >= 45) {
                        ref = pointerHistory[i];
                        break;
                    }
                }
                const dtSec = Math.max(0.016, (latest.t - ref.t) / 1000);
                return {
                    vx: (latest.x - ref.x) / dtSec,
                    vy: (latest.y - ref.y) / dtSec,
                };
            };

            const onPointerMove = (e) => {
                if (!card.isDragging || (activePointerId !== null && e.pointerId !== activePointerId)) return;
                const now = performance.now();
                pointerHistory.push({ t: now, x: e.clientX, y: e.clientY });
                if (pointerHistory.length > 8) pointerHistory.shift();

                const rawDx = e.clientX - startPointerX;
                const rawDy = e.clientY - startPointerY;
                const dist = Math.hypot(rawDx, rawDy);
                const scale = dist > MAX_PULL_DISTANCE ? MAX_PULL_DISTANCE / dist : 1;
                const clampedDx = rawDx * scale;
                const clampedDy = rawDy * scale;

                card.x = card.anchorX + clampedDx;
                card.y = card.anchorY + clampedDy;

                const tilt = Math.max(-24, Math.min(24, clampedDx * 0.14));
                card.el.style.transform = `translate3d(${card.x - 48}px, ${card.y - 36}px, 0) rotate(${tilt.toFixed(1)}deg) scale(1.04)`;

                const flick = getFlickVelocity();
                const throwVec = computeThrowVector(clampedDx, clampedDy, flick.vx, flick.vy);
                if (throwVec) {
                    window.__hoopDragAnchor = { x: card.anchorX, y: card.anchorY };
                    renderTrajectoryDots(card.x, card.y, throwVec.vx, throwVec.vy);
                } else {
                    clearTrajectoryDots();
                }
            };

            const endDrag = (e) => {
                if (!card.isDragging) return;
                if (e && activePointerId !== null && e.pointerId !== activePointerId) return;

                card.isDragging = false;
                card.el.style.cursor = 'grab';
                window.removeEventListener('pointermove', onPointerMove);
                window.removeEventListener('pointerup', endDrag);
                window.removeEventListener('pointercancel', endDrag);

                if (activePointerId !== null) {
                    try {
                        card.el.releasePointerCapture(activePointerId);
                    } catch (_) {
                        // noop
                    }
                    activePointerId = null;
                }

                clearTrajectoryDots();

                const dx = card.x - card.anchorX;
                const dy = card.y - card.anchorY;
                const flick = getFlickVelocity();

                // Cek apakah user menaruh/drag langsung tepat di atas ring kanan
                const metrics = getMetrics();
                const droppedDirectInRim =
                    card.x >= metrics.rimLeft - 14 &&
                    card.x <= metrics.boardRight + 14 &&
                    card.y >= metrics.boardTop - 24 &&
                    card.y <= metrics.rimY + 28;

                if (droppedDirectInRim) {
                    animateQuickShot(card);
                    return;
                }

                const throwVec = computeThrowVector(dx, dy, flick.vx, flick.vy);
                if (throwVec) {
                    card.isFlying = true;
                    sfx.playLaunch();
                    flyingProjectiles.push({
                        card,
                        x: card.x,
                        y: card.y,
                        vx: throwVec.vx,
                        vy: throwVec.vy,
                        rotation: 0,
                        omega: 190 + Math.random() * 140,
                        scored: false,
                        scoringProgress: 0,
                        bouncedFloor: false,
                    });
                    ensureLoop();
                    return;
                }

                // Snap back ke titik lempar di kiri
                card.el.style.transition = 'transform 0.28s cubic-bezier(0.22, 1, 0.36, 1)';
                card.x = card.anchorX;
                card.y = card.anchorY;
                card.el.style.zIndex = '30';
                card.el.style.transform = `translate3d(${card.x - 48}px, ${card.y - 36}px, 0) rotate(0deg) scale(1)`;
            };

            card.el.addEventListener('pointerdown', (e) => {
                if (card.isFlying) return;
                if (e.button !== undefined && e.button !== 0 && e.pointerType === 'mouse') return;
                e.preventDefault();
                card.isDragging = true;
                card.el.style.transition = 'none';
                card.el.style.zIndex = '45';
                card.el.style.cursor = 'grabbing';
                activePointerId = e.pointerId;
                pointerHistory = [{ t: performance.now(), x: e.clientX, y: e.clientY }];

                try {
                    card.el.setPointerCapture(e.pointerId);
                } catch (_) {
                    // noop
                }

                startPointerX = e.clientX;
                startPointerY = e.clientY;
                window.addEventListener('pointermove', onPointerMove);
                window.addEventListener('pointerup', endDrag);
                window.addEventListener('pointercancel', endDrag);
            });
        }

        function ensureLoop() {
            if (rafId !== null) return;
            lastTime = performance.now();
            rafId = requestAnimationFrame(tick);
        }

        function tick(now) {
            const dt = Math.min(0.032, Math.max(0.004, (now - lastTime) / 1000));
            lastTime = now;
            const metrics = getMetrics();
            let keepRunning = false;

            // 1. Update net spring
            if (
                Math.abs(netSpring.dx) > 0.05 ||
                Math.abs(netSpring.dy) > 0.05 ||
                Math.abs(netSpring.vx) > 0.2 ||
                Math.abs(netSpring.vy) > 0.2
            ) {
                const k = 175;
                const damping = 9.5;
                const ax = -k * netSpring.dx - damping * netSpring.vx;
                const ay = -k * netSpring.dy - damping * netSpring.vy;
                netSpring.vx += ax * dt;
                netSpring.vy += ay * dt;
                netSpring.dx += netSpring.vx * dt;
                netSpring.dy += netSpring.vy * dt;
                renderNet(netSpring.dx, netSpring.dy);
                keepRunning = true;
            } else if (netSpring.dx !== 0 || netSpring.dy !== 0) {
                netSpring.dx = 0;
                netSpring.dy = 0;
                netSpring.vx = 0;
                netSpring.vy = 0;
                renderNet(0, 0);
            }

            // 2. Confetti
            for (let i = particles.length - 1; i >= 0; i--) {
                const p = particles[i];
                p.life += dt;
                if (p.life >= p.maxLife) {
                    p.el.remove();
                    particles.splice(i, 1);
                    continue;
                }
                p.vy += 580 * dt;
                p.x += p.vx * dt;
                p.y += p.vy * dt;
                p.el.style.transform = `translate3d(${p.x}px, ${p.y}px, 0)`;
                p.el.style.opacity = (1 - p.life / p.maxLife).toFixed(2);
                keepRunning = true;
            }

            // 3. Flying file projectiles (side-view physics)
            for (let i = flyingProjectiles.length - 1; i >= 0; i--) {
                const proj = flyingProjectiles[i];
                const card = proj.card;

                if (proj.scored) {
                    proj.scoringProgress += dt * 3.8;
                    proj.x += (metrics.rimCenterX - proj.x) * 10 * dt;
                    proj.y += 175 * dt;
                    const scale = Math.max(0.22, 1 - proj.scoringProgress * 0.78);
                    const opacity = Math.max(0, 1 - proj.scoringProgress);
                    card.el.style.transform = `translate3d(${proj.x - 48}px, ${proj.y - 36}px, 0) rotate(${proj.rotation.toFixed(1)}deg) scale(${scale.toFixed(2)})`;
                    card.el.style.opacity = opacity.toFixed(2);

                    if (proj.scoringProgress >= 1) {
                        if (card.el && card.el.parentNode) {
                            card.el.parentNode.removeChild(card.el);
                        }
                        const idx = stagedCards.indexOf(card);
                        if (idx !== -1) stagedCards.splice(idx, 1);
                        flyingProjectiles.splice(i, 1);

                        scoredFiles.push(card.file);
                        layoutStagedCards();

                        if (typeof config.onFileScored === 'function') {
                            config.onFileScored(card.file, {
                                scoredFiles: scoredFiles.slice(),
                                remainingCount: stagedCards.length,
                            });
                        }
                    } else {
                        keepRunning = true;
                    }
                    continue;
                }

                const prevX = proj.x;
                const prevY = proj.y;
                proj.vy += GRAVITY * dt;
                proj.x += proj.vx * dt;
                proj.y += proj.vy * dt;
                proj.rotation += proj.omega * dt;

                // Pantulan Papan Pantul Sisi Kanan (Bank Shot!)
                if (
                    !proj.isQuickShot &&
                    prevX <= metrics.boardLeft &&
                    proj.x >= metrics.boardLeft - 10 &&
                    proj.x <= metrics.boardRight + 14 &&
                    proj.y >= metrics.boardTop - 8 &&
                    proj.y <= metrics.boardBottom + 4 &&
                    proj.vx > 0
                ) {
                    proj.x = metrics.boardLeft - 11;
                    // Arahkan sedikit ke tengah ring supaya bank-shot terasa asyik
                    proj.vx = -Math.max(70, Math.min(230, proj.vx * 0.34));
                    if (proj.y < metrics.rimY - 12) {
                        proj.vy = Math.max(20, proj.vy * 0.45);
                    }
                    flashBackboard();
                    sfx.playRimBounce();
                }

                // Tumbukan bibir ring depan & belakang (side view)
                if (!proj.isQuickShot) {
                    const rimFrontX = metrics.rimLeft + 2;
                    const rimBackX = metrics.rimRight - 2;
                    const rimHitRadius = 9.5;
                    for (const postX of [rimFrontX, rimBackX]) {
                        const dist = Math.hypot(proj.x - postX, proj.y - metrics.rimY);
                        if (dist < rimHitRadius && dist > 0.01) {
                            const nx = (proj.x - postX) / dist;
                            const ny = (proj.y - metrics.rimY) / dist;
                            const dot = proj.vx * nx + proj.vy * ny;
                            if (dot < 0) {
                                proj.vx = (proj.vx - 2 * dot * nx) * 0.6;
                                proj.vy = (proj.vy - 2 * dot * ny) * 0.6;
                                proj.x = postX + nx * (rimHitRadius + 1);
                                proj.y = metrics.rimY + ny * (rimHitRadius + 1);
                                sfx.playRimBounce();
                            }
                        }
                    }
                }

                // Cek masuk ring dari atas ke bawah
                const crossedRim = prevY <= metrics.rimY + 6 && proj.y >= metrics.rimY - 2 && proj.vy > 0;
                const insideRim = proj.x >= metrics.rimLeft + 5 && proj.x <= metrics.rimRight - 5;

                if (crossedRim && insideRim) {
                    proj.scored = true;
                    proj.scoringProgress = 0;
                    card.el.style.zIndex = '25';
                    triggerNetSwish(proj.vx, proj.vy);
                    spawnConfetti(metrics.rimCenterX, metrics.rimY + 12);
                    sfx.playSwish();
                    keepRunning = true;
                    continue;
                }

                const outBounds = proj.x < -40 || proj.x > metrics.stageWidth + 40;
                const hitFloor = proj.y >= metrics.courtFloorY;

                if (hitFloor || outBounds) {
                    if (hitFloor && !proj.bouncedFloor && Math.abs(proj.vy) > 160 && !outBounds) {
                        proj.bouncedFloor = true;
                        proj.y = metrics.courtFloorY;
                        proj.vy = -proj.vy * 0.34;
                        proj.vx *= 0.55;
                        sfx.playRimBounce();
                        keepRunning = true;
                    } else {
                        card.isFlying = false;
                        card.el.style.transition = 'transform 0.36s cubic-bezier(0.22, 1, 0.36, 1)';
                        card.x = card.anchorX;
                        card.y = card.anchorY;
                        card.el.style.zIndex = '30';
                        card.el.style.transform = `translate3d(${card.x - 48}px, ${card.y - 36}px, 0) rotate(0deg) scale(1)`;
                        flyingProjectiles.splice(i, 1);
                        continue;
                    }
                }

                card.el.style.transform = `translate3d(${proj.x - 48}px, ${proj.y - 36}px, 0) rotate(${proj.rotation.toFixed(1)}deg) scale(0.95)`;
                keepRunning = true;
            }

            if (keepRunning) {
                rafId = requestAnimationFrame(tick);
            } else {
                rafId = null;
            }
        }

        function stageFile(file) {
            const existsInStaged = stagedCards.some(
                c => c.file.name === file.name && c.file.size === file.size && c.file.lastModified === file.lastModified
            );
            const existsInScored = scoredFiles.some(
                f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified
            );
            if (existsInStaged || existsInScored) return;

            const ext = getExtension(file.name);
            const cardEl = document.createElement('div');
            cardEl.className = 'group absolute top-0 left-0 z-30 w-[96px] cursor-grab select-none';
            cardEl.setAttribute('draggable', 'false');
            cardEl.style.touchAction = 'none';
            cardEl.innerHTML = createFileCardMarkup(file.name, ext, file.size, true);

            const quickBtn = document.createElement('button');
            quickBtn.type = 'button';
            quickBtn.title = 'Lempar otomatis ke ring';
            quickBtn.className = 'absolute -top-2 right-1.5 flex h-5 w-5 items-center justify-center rounded-full border border-amber-300 bg-white text-[10px] font-black text-amber-700 shadow-xs transition hover:scale-110 hover:bg-amber-50 cursor-pointer';
            quickBtn.innerHTML = '↗';
            quickBtn.addEventListener('pointerdown', (e) => e.stopPropagation());
            quickBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                animateQuickShot(cardObj);
            });
            cardEl.appendChild(quickBtn);

            const rmBtn = document.createElement('button');
            rmBtn.type = 'button';
            rmBtn.title = 'Batal pilih file ini';
            rmBtn.className = 'absolute -top-2 left-1.5 flex h-5 w-5 items-center justify-center rounded-full border border-slate-200 bg-white text-[10px] font-black text-slate-500 shadow-xs transition hover:scale-110 hover:text-rose-600 cursor-pointer';
            rmBtn.innerHTML = '×';
            rmBtn.addEventListener('pointerdown', (e) => e.stopPropagation());
            rmBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                removeStagedCard(cardObj);
            });
            cardEl.appendChild(rmBtn);

            stageEl.appendChild(cardEl);

            const cardObj = {
                file,
                el: cardEl,
                anchorX: 70,
                anchorY: 270,
                x: 70,
                y: 270,
                isDragging: false,
                isFlying: false,
            };

            attachDragHandlers(cardObj);
            stagedCards.push(cardObj);
            layoutStagedCards();
        }

        function resetAll() {
            stagedCards.forEach(c => {
                if (c.el && c.el.parentNode) c.el.parentNode.removeChild(c.el);
            });
            flyingProjectiles.forEach(p => {
                if (p.card && p.card.el && p.card.el.parentNode) {
                    p.card.el.parentNode.removeChild(p.card.el);
                }
            });
            stagedCards = [];
            scoredFiles = [];
            flyingProjectiles = [];
            clearTrajectoryDots();
            renderNet(0, 0);
            layoutStagedCards();
        }

        function removeScoredFileAt(index) {
            scoredFiles.splice(index, 1);
            layoutStagedCards();
        }

        if (soundToggleEl) {
            soundToggleEl.addEventListener('click', () => {
                sfx.enabled = !sfx.enabled;
                soundToggleEl.dataset.enabled = sfx.enabled ? 'true' : 'false';
                soundToggleEl.classList.toggle('text-slate-700', sfx.enabled);
                soundToggleEl.classList.toggle('text-slate-300', !sfx.enabled);
            });
        }

        stageEl.addEventListener('dragover', (e) => {
            e.preventDefault();
            if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy';
        });

        stageEl.addEventListener('drop', (e) => {
            e.preventDefault();
            const files = Array.from(e.dataTransfer?.files || []);
            files.forEach(f => stageFile(f));
        });

        window.addEventListener('resize', layoutStagedCards);
        renderNet(0, 0);
        layoutStagedCards();

        return {
            addFiles(fileList, replaceExisting = false) {
                if (replaceExisting) resetAll();
                Array.from(fileList || []).forEach(f => stageFile(f));
            },
            resetAll,
            removeScoredFileAt,
            relayout: layoutStagedCards,
            getScoredFiles: () => scoredFiles.slice(),
            getStagedFiles: () => stagedCards.map(c => c.file),
        };
    };
})(window);
