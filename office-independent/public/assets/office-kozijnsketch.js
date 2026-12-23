(() => {
    'use strict';

    const initialized = new WeakSet();

    function init(box) {
        if (initialized.has(box)) return;

        const canvas = box.querySelector(
            '[data-kozijn-canvas]'
        );
        const input = box.querySelector(
            '[data-kozijn-sketch-data]'
        );

        if (!canvas || !input) return;

        const ctx = canvas.getContext('2d');
        if (!ctx) return;

        initialized.add(box);

        let lines = [];

        try {
            lines = JSON.parse(input.value || '[]');
            if (!Array.isArray(lines)) lines = [];
        } catch {
            lines = [];
        }

        let start = null;
        let active = null;
        const freehand = canvas.hasAttribute('data-freehand');
        let strokeStart = 0;

        function drawLine(line) {
            ctx.beginPath();
            ctx.moveTo(
                line.x1 * canvas.width,
                line.y1 * canvas.height
            );
            ctx.lineTo(
                line.x2 * canvas.width,
                line.y2 * canvas.height
            );
            ctx.stroke();
        }

        function draw(preview = null) {
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(
                0, 0, canvas.width, canvas.height
            );

            ctx.strokeStyle = '#dce3e9';
            ctx.lineWidth = 1;

            for (let x = 0; x < canvas.width; x += 20) {
                ctx.beginPath();
                ctx.moveTo(x, 0);
                ctx.lineTo(x, canvas.height);
                ctx.stroke();
            }

            for (let y = 0; y < canvas.height; y += 20) {
                ctx.beginPath();
                ctx.moveTo(0, y);
                ctx.lineTo(canvas.width, y);
                ctx.stroke();
            }

            ctx.strokeStyle = '#17324d';
            ctx.lineWidth = 2;

            lines.forEach(drawLine);

            if (preview) drawLine(preview);
        }

        function point(event) {
            const rect = canvas.getBoundingClientRect();

            return {
                x: Math.max(0, Math.min(1,
                    (event.clientX - rect.left) / rect.width
                )),
                y: Math.max(0, Math.min(1,
                    (event.clientY - rect.top) / rect.height
                ))
            };
        }

        function segment(a, b) {
            return {
                x1: a.x, y1: a.y,
                x2: b.x, y2: b.y
            };
        }

        function save() {
            input.value = lines.length
                ? JSON.stringify(lines) : '';

            input.dispatchEvent(
                new Event('change', { bubbles: true })
            );

            draw();
        }

        canvas.addEventListener('pointerdown', event => {
            if (active !== null || lines.length >= 1000) {
                return;
            }

            event.preventDefault();
            active = event.pointerId;
            start = point(event);
            strokeStart = lines.length;
            canvas.setPointerCapture(active);
        });

        canvas.addEventListener('pointermove', event => {
            if (start && event.pointerId === active) {
                const end = point(event);

                if (freehand) {
                    if (lines.length < 1000 &&
                        Math.hypot(
                            end.x - start.x,
                            end.y - start.y
                        ) > 0.002) {
                        lines.push(segment(start, end));
                        start = end;
                        draw();
                    }
                } else {
                    draw(segment(start, end));
                }
            }
        });

        canvas.addEventListener('pointerup', event => {
            if (!start || event.pointerId !== active) {
                return;
            }

            const end = point(event);

            if (lines.length < 1000 && Math.hypot(
                end.x - start.x,
                end.y - start.y
            ) > 0.002) {
                lines.push(segment(start, end));
            }

            start = null;
            active = null;
            save();
        });

        canvas.addEventListener('pointercancel', () => {
            if (freehand) {
                lines.splice(strokeStart);
            }
            start = null;
            active = null;
            draw();
        });

        box.querySelector('[data-sketch-undo]')
            .addEventListener('click', () => {
                lines.pop();
                save();
            });

        box.querySelector('[data-sketch-clear]')
            .addEventListener('click', () => {
                if (window.confirm('Schets wissen?')) {
                    lines = [];
                    save();
                }
            });

        draw();
    }

    function scan() {
        document.querySelectorAll(
            '[data-kozijn-sketch]'
        ).forEach(init);
    }

    function start() {
        scan();

        document.querySelectorAll(
            '.office-kozijnopname'
        ).forEach(section => {
            new MutationObserver(scan).observe(
                section,
                { childList: true, subtree: true }
            );
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded', start
        );
    } else {
        start();
    }
})();
