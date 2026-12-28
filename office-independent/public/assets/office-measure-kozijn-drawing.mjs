const MAX_LINES = 1000;

export function normalizePoint(x, y, rect) {
    if (!(rect.width > 0 && rect.height > 0)) {
        throw new Error('INVALID_CANVAS');
    }

    const clamp = value =>
        Math.round(
            Math.max(0, Math.min(1, value)) * 100000
        ) / 100000;

    return {
        x: clamp((x - rect.left) / rect.width),
        y: clamp((y - rect.top) / rect.height)
    };
}

export function parseDrawing(value) {
    const lines = typeof value === 'string'
        ? JSON.parse(value || '[]')
        : value;

    if (!Array.isArray(lines)
        || lines.length > MAX_LINES) {
        throw new Error('INVALID_DRAWING');
    }

    return lines.map(line => {
        if (!line || typeof line !== 'object') {
            throw new Error('INVALID_LINE');
        }

        const result = {};

        for (const key of ['x1','y1','x2','y2']) {
            const n = line[key];

            if (typeof n !== 'number'
                || !Number.isFinite(n)
                || n < 0 || n > 1) {
                throw new Error('INVALID_COORDINATE');
            }

            result[key] =
                Math.round(n * 100000) / 100000;
        }

        return result;
    });
}

export function appendLine(lines, start, end) {
    if (lines.length >= MAX_LINES) {
        throw new Error('DRAWING_LIMIT');
    }

    const line = parseDrawing([{
        x1: start.x,
        y1: start.y,
        x2: end.x,
        y2: end.y
    }])[0];

    return [...lines, line];
}

const titles = {
    situatieschets: 'Situatieschets',
    schets_binnen: 'Kozijnschets binnenzijde',
    schets_buiten: 'Kozijnschets buitenzijde',
    handtekening: 'Handtekening'
};

export function openMeasureDrawing(key, initial = '[]') {
    if (!Object.hasOwn(titles, key)) {
        return Promise.reject(
            new Error('UNKNOWN_DRAWING_TYPE')
        );
    }

    return new Promise((resolve, reject) => {
        let lines;

        try {
            lines = parseDrawing(initial);
        } catch (error) {
            reject(error);
            return;
        }

        const history = [];
        const signature = key === 'handtekening';

        const dialog = document.createElement('dialog');
        dialog.className = 'measure-drawing-dialog';

        const title = document.createElement('h2');
        title.textContent = titles[key];

        const canvas = document.createElement('canvas');

        canvas.width = 640;
        canvas.height = signature ? 200 : 400;
        canvas.className = 'measure-drawing-canvas';

        canvas.setAttribute('aria-label', titles[key]);

        const status = document.createElement('p');
        status.setAttribute('role', 'status');

        const ctx = canvas.getContext('2d');

        if (!ctx) {
            reject(new Error('CANVAS_UNAVAILABLE'));
            return;
        }

        let start = null;
        let current = null;
        let pointer = null;
        let strokeStart = 0;

        function drawLine(line, color = '#111827') {
            ctx.strokeStyle = color;
            ctx.lineWidth = signature ? 2.8 : 2;
            ctx.lineCap = 'round';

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

        function redraw() {
            ctx.fillStyle = '#ffffff';

            ctx.fillRect(
                0, 0, canvas.width, canvas.height
            );

            if (!signature) {
                ctx.strokeStyle = '#dce4ec';
                ctx.lineWidth = 0.6;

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
            }

            lines.forEach(line => drawLine(line));

            if (!signature && start && current) {
                drawLine({
                    x1: start.x,
                    y1: start.y,
                    x2: current.x,
                    y2: current.y
                }, '#2563eb');
            }

            status.textContent =
                lines.length + ' / ' + MAX_LINES
                + ' lijnsegmenten';
        }

        function point(event) {
            return normalizePoint(
                event.clientX,
                event.clientY,
                canvas.getBoundingClientRect()
            );
        }

        function cancelStroke() {
            if (pointer === null) return;

            lines = lines.slice(0, strokeStart);

            pointer = null;
            start = null;
            current = null;

            redraw();
        }

        canvas.addEventListener('pointerdown', event => {
            if (pointer !== null
                || lines.length >= MAX_LINES) return;

            event.preventDefault();

            pointer = event.pointerId;
            strokeStart = lines.length;
            start = point(event);
            current = start;

            canvas.setPointerCapture(pointer);
        });

        canvas.addEventListener('pointermove', event => {
            if (event.pointerId !== pointer) return;

            const next = point(event);

            if (signature && lines.length < MAX_LINES) {
                const distance = Math.hypot(
                    next.x - current.x,
                    next.y - current.y
                );

                if (distance >= 0.002) {
                    lines = appendLine(
                        lines, current, next
                    );

                    current = next;
                }

            } else if (!signature) {
                current = next;
            }

            redraw();
        });

        canvas.addEventListener('pointerup', event => {
            if (event.pointerId !== pointer) return;

            if (!signature && lines.length < MAX_LINES) {
                const end = point(event);

                if (Math.hypot(
                    end.x - start.x,
                    end.y - start.y
                ) >= 0.002) {
                    lines = appendLine(lines, start, end);
                }
            }

            if (lines.length > strokeStart) {
                history.push(strokeStart);
            }

            pointer = null;
            start = null;
            current = null;

            redraw();
        });

        canvas.addEventListener(
            'pointercancel', cancelStroke
        );

        canvas.addEventListener(
            'lostpointercapture', cancelStroke
        );

        const actions = document.createElement('div');
        actions.className = 'measure-drawing-actions';

        function button(label, action) {
            const node = document.createElement('button');

            node.type = 'button';
            node.textContent = label;
            node.addEventListener('click', action);

            actions.append(node);
        }

        let finished = false;

        function finish(value) {
            if (finished) return;

            finished = true;

            dialog.close();
            dialog.remove();

            resolve(value);
        }

        button('Ongedaan maken', () => {
            cancelStroke();

            if (history.length) {
                lines = lines.slice(0, history.pop());
            } else {
                lines = lines.slice(0, -1);
            }

            redraw();
        });

        button('Wissen', () => {
            if (!globalThis.confirm(
                'De volledige tekening wissen?'
            )) return;

            cancelStroke();
            lines = [];
            history.length = 0;

            redraw();
        });

        button('Annuleren', () => finish(null));

        button('Gereed', () => {
            cancelStroke();
            finish(JSON.stringify(parseDrawing(lines)));
        });

        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            finish(null);
        });

        dialog.append(title, canvas, status, actions);

        document.body.append(dialog);

        redraw();

        try {
            dialog.showModal();
        } catch (error) {
            dialog.remove();
            reject(error);
        }
    });
}
