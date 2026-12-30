import type { Page } from '@playwright/test';

/** What changed, in the picture taken after it. A height or a width of 0 is where something was taken away. */
export type Area = { x: number; y: number; width: number; height: number };

/**
 * Two pictures of one page: where the later one differs, and that picture with those places marked, also made small
 * enough to be sent along with an answer. Told in a
 * browser, which reads and writes PNG by itself; $page is an empty one, never a page of the site.
 *
 * Rows of the two pictures are paired first, as a diff pairs the lines of a text. A banner put on top moves
 * everything under it, and a comparison place by place would mark the whole page. A page shorter than the $window
 * it was seen in has an empty end that is nobody's: it grows as the page gets shorter, and is no change. The end of
 * a longer page may look the same and be its own, so no more of it is left out than the shorter one had.
 */
export async function compare(page: Page, before: Buffer, after: Buffer, window: number): Promise<{ areas: Area[]; marked: Buffer; small: Buffer }> {
    const { areas, marked, small } = await page.evaluate(async ([wasPng, isPng, window]) => {
        const TILE = 8; // what changed is told to this many pixels
        const NEAR = 3; // so many tiles apart are still one area
        const SLIGHT = 2; // a step of a colour nobody sees
        const SMALL = { width: 640, height: 1280 }; // the small picture fits into this

        const read = async (png: string) => {
            const image = new Image();
            image.src = `data:image/png;base64,${png}`;
            await image.decode();
            const [width, height] = [image.naturalWidth, image.naturalHeight];
            const canvas = Object.assign(document.createElement('canvas'), { width, height });
            const context = canvas.getContext('2d', { willReadFrequently: true }) as CanvasRenderingContext2D;
            context.drawImage(image, 0, 0);
            const bytes = context.getImageData(0, 0, width, height).data;
            const pixels = new Uint32Array(bytes.buffer);
            const rows = Array.from({ length: height }, (_, y) => {
                let [a, b] = [2166136261, 5381];
                for (let at = y * width; at < (y + 1) * width; at++) {
                    a = Math.imul(a ^ pixels[at], 16777619);
                    b = Math.imul(b, 33) + pixels[at] | 0;
                }
                return `${width}:${a}:${b}`;
            });
            return { width, height, canvas, context, bytes, rows };
        };
        const [was, is] = [await read(wasPng), await read(isPng)];
        const last = is.rows[is.height - 1];
        if ((was.height <= window || is.height <= window) && was.rows[was.height - 1] === last) {
            const [wasEnd, isEnd] = [was, is].map(({ rows, height }) => height - 1 - rows.findLastIndex((row) => row !== last));
            [was.height, is.height] = [
                was.height - (was.height <= window ? wasEnd : Math.min(wasEnd, isEnd)),
                is.height - (is.height <= window ? isEnd : Math.min(wasEnd, isEnd)),
            ];
        }

        // A row found once in each picture is the same row, and so are the equal ones next to it. Of those, the longest
        // line of rows that keep their order: what crosses it was moved, and a move is a change.
        const from = new Int32Array(is.height).fill(-1);
        const to = new Int32Array(was.height).fill(-1);
        const pair = (y: number, b: number): void => {
            if (y < 0 || b < 0 || y >= is.height || b >= was.height || from[y] !== -1 || to[b] !== -1 || is.rows[y] !== was.rows[b]) return;
            from[y] = b;
            to[b] = y;
        };
        const once = (rows: string[]): Map<string, number> => {
            const at = new Map<string, number>();
            rows.forEach((row, y) => at.set(row, at.has(row) ? -1 : y));
            return at;
        };
        const [wasOnce, isOnce] = [once(was.rows), once(is.rows)];
        const same = [...isOnce].map(([row, y]) => [y, wasOnce.get(row) ?? -1]).filter(([y, b]) => y !== -1 && b !== -1);
        const before = new Int32Array(same.length).fill(-1);
        const ends: number[] = [];
        same.forEach(([, b], i) => {
            let [low, high] = [0, ends.length];
            while (low < high) {
                const middle = (low + high) >> 1;
                if (same[ends[middle]][1] < b) low = middle + 1; else high = middle;
            }
            if (low > 0) before[i] = ends[low - 1];
            ends[low] = i;
        });
        for (let i = ends.length > 0 ? ends[ends.length - 1] : -1; i !== -1; i = before[i]) pair(same[i][0], same[i][1]);
        pair(0, 0);
        pair(is.height - 1, was.height - 1);
        for (let y = 0; y < is.height; y++) if (from[y] !== -1) pair(y + 1, from[y] + 1);
        for (let y = is.height - 1; y >= 0; y--) if (from[y] !== -1) pair(y - 1, from[y] - 1);

        const across = Math.ceil(is.width / TILE);
        const down = Math.ceil(is.height / TILE);
        const tiles = new Uint8Array(across * down);
        const gone: { x: number; y: number; width: number; height: number }[] = [];
        const differs = (y: number, b: number, x: number): boolean => {
            if (x >= was.width) return true;
            const [i, j] = [(y * is.width + x) * 4, (b * was.width + x) * 4];
            return [0, 1, 2, 3].some((c) => Math.abs(is.bytes[i + c] - was.bytes[j + c]) > SLIGHT);
        };
        let [y, due] = [0, 0]; // the row looked at, and the row of before that should stand there
        for (;;) {
            const start = y;
            let marked = false;
            while (y < is.height && from[y] === -1) y++;
            // What stood between the same two rows before.
            const end = y === is.height ? was.height : from[y];
            for (let at = start; at < y; at++) {
                const b = due + at - start;
                for (let x = 0; x < is.width; x++) {
                    if (b < end && !differs(at, b, x)) continue;
                    tiles[Math.floor(at / TILE) * across + Math.floor(x / TILE)] = 1;
                    marked = true;
                }
            }
            // More stood there before, and what stands there now does not show it.
            if (!marked && due + y - start < end) gone.push({ x: 0, y, width: is.width, height: 0 });
            if (y === is.height) break;
            due = from[y] + 1;
            y++;
        }

        // A page that no longer reaches past the window: what stood on its right is gone.
        if (is.width < was.width) gone.push({ x: is.width, y: 0, width: 0, height: is.height });

        // Tiles near each other are one area, and so are areas that lie over one another.
        const boxes: [number, number, number, number][] = [];
        for (let tile = 0; tile < tiles.length; tile++) {
            if (tiles[tile] !== 1) continue;
            const box: [number, number, number, number] = [across, down, -1, -1];
            const next = [tile];
            tiles[tile] = 2;
            while (next.length > 0) {
                const at = next.pop() as number;
                const [x, y] = [at % across, Math.floor(at / across)];
                [box[0], box[1], box[2], box[3]] = [Math.min(box[0], x), Math.min(box[1], y), Math.max(box[2], x), Math.max(box[3], y)];
                for (let v = Math.max(0, y - NEAR); v <= Math.min(down - 1, y + NEAR); v++) {
                    for (let u = Math.max(0, x - NEAR); u <= Math.min(across - 1, x + NEAR); u++) {
                        if (tiles[v * across + u] === 1) { tiles[v * across + u] = 2; next.push(v * across + u); }
                    }
                }
            }
            for (let i = 0; i < boxes.length;) {
                const other = boxes[i];
                if (other[0] > box[2] || box[0] > other[2] || other[1] > box[3] || box[1] > other[3]) { i++; continue; }
                [box[0], box[1], box[2], box[3]] = [Math.min(box[0], other[0]), Math.min(box[1], other[1]), Math.max(box[2], other[2]), Math.max(box[3], other[3])];
                boxes.splice(i, 1);
                i = 0;
            }
            boxes.push(box);
        }
        const areas = boxes.map(([left, top, right, bottom]) => {
            const [x, y] = [left * TILE, top * TILE];
            return { x, y, width: Math.min((right + 1) * TILE, is.width) - x, height: Math.min((bottom + 1) * TILE, is.height) - y };
        }).concat(gone).sort((a, b) => a.y - b.y || a.x - b.x);

        // An edge of two colours: one of them is seen on any page.
        for (const { x, y, width, height } of areas) {
            is.context.fillStyle = 'rgba(230, 0, 109, .12)';
            is.context.fillRect(x, y, width, height);
            for (const [colour, line] of [['#ffffff', 5], ['#e6006d', 3]] as const) {
                is.context.strokeStyle = colour;
                is.context.lineWidth = line;
                is.context.strokeRect(Math.min(x + 2.5, is.canvas.width - 2.5), Math.min(Math.max(y, 2.5), is.canvas.height - 2.5), Math.max(width - 5, 0), Math.max(height - 5, 0));
            }
        }
        const png = (canvas: HTMLCanvasElement): string => canvas.toDataURL('image/png').split(',')[1];
        const scale = Math.min(1, SMALL.width / is.canvas.width, SMALL.height / is.canvas.height);
        const size = { width: Math.max(1, Math.round(is.canvas.width * scale)), height: Math.max(1, Math.round(is.canvas.height * scale)) };
        const small = Object.assign(document.createElement('canvas'), size);
        const drawn = small.getContext('2d') as CanvasRenderingContext2D;
        drawn.imageSmoothingQuality = 'high';
        drawn.drawImage(is.canvas, 0, 0, size.width, size.height);
        return { areas, marked: png(is.canvas), small: png(small) };
    }, [before.toString('base64'), after.toString('base64'), window] as const);

    return { areas, marked: Buffer.from(marked, 'base64'), small: Buffer.from(small, 'base64') };
}
