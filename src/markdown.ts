/**
 * The little Markdown an answer may hold, read into plain data. HTML is only text here, pictures are never loaded,
 * and a link always carries its real address, so that a page can show it.
 */
export type Inline = { kind: 'text'; text: string } | { kind: 'code'; text: string } | { kind: 'bold'; in: Inline[] } | { kind: 'soft'; in: Inline[] } | { kind: 'link'; href: string };
export type Block = { kind: 'text'; in: Inline[] } | { kind: 'title'; in: Inline[] } | { kind: 'code'; text: string } | { kind: 'list'; ordered: boolean; start: number; items: { level: number; number?: number; in: Inline[] }[] } | { kind: 'table'; head: Inline[][]; rows: Inline[][][] };

/** Signs without a shape can turn the order of what is read around. */
const clean = (text: string) => text.replace(/[\u0000-\u0008\u000B-\u001F\u007F-\u009F\u200B\u200E\u200F\u202A-\u202E\u2060-\u2069\uFEFF]/g, '');

/** The address as a browser goes to it, or null when it is none for the web. */
export function address(given: string): string | null {
    try {
        const url = new URL(given);
        return (url.protocol === 'https:' || url.protocol === 'http:') && !url.username && !url.password ? url.href : null;
    } catch {
        return null;
    }
}

/** Whether the address is only a page: a name and a path, with nothing in it that could carry something out. */
export function plain(href: string): boolean {
    const url = new URL(href);
    return !href.includes('?') && !href.includes('#') && (url.port === '' || url.port === '443') && url.protocol === 'https:' && href.length <= 200 && !/%|[^/]{41,}/.test(url.pathname) && !/(?:[^.]{25,}|(?:[^.]+\.){5,})/.test(url.hostname) && !url.hostname.includes('xn--');
}

const PARTS = /(`+)([^`]+?)\1(?!`)|!?\[([^\]\n]{0,300})\]\(\s*<?([^\s)<>]{1,2000})>?(?:\s+"[^"\n]*")?\s*\)|\*\*(?=\S)([^\n]+?)(?<=\S)\*\*|(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=[^\s*])\*(?![\w*])|(https?:\/\/[^\s<>"'`]+)/g;

export function inline(text: string, depth = 0): Inline[] {
    const all: Inline[] = [];
    const say = (one: string) => {
        const last = all.at(-1);
        if (one === '') return;
        if (last?.kind === 'text') last.text += one;
        else all.push({ kind: 'text', text: one });
    };
    let at = 0;
    for (const found of text.matchAll(PARTS)) {
        say(text.slice(at, found.index));
        at = found.index + found[0].length;
        const [whole, , code, label, target, bold, soft, bare] = found;
        if (code !== undefined) all.push({ kind: 'code', text: code });
        else if (target !== undefined) {
            const href = address(target);
            const name = (label ?? '').trim();
            // The label is only text. What can be pressed is the address, in full.
            if (!href) say(name || target);
            else {
                if (name && address(name) !== href) say(`${name} (`);
                all.push({ kind: 'link', href });
                if (name && address(name) !== href) say(')');
            }
        } else if (bold !== undefined && depth < 3) all.push({ kind: 'bold', in: inline(bold, depth + 1) });
        else if (soft !== undefined && depth < 3) all.push({ kind: 'soft', in: inline(soft, depth + 1) });
        else if (bare !== undefined) {
            const end = bare.match(/[.,;:!?)\]*]+$/)?.[0] ?? '';
            const href = address(bare.slice(0, bare.length - end.length));
            if (href) all.push({ kind: 'link', href });
            else say(bare.slice(0, bare.length - end.length));
            say(end);
        } else say(whole);
    }
    say(text.slice(at));
    return all;
}

const LONGEST = 4000;

/** A title without the signs around it. Counted from the end, so that nothing is tried twice. */
function bare(text: string): string {
    let end = text.trimEnd().length;
    while (end > 0 && text[end - 1] === '#') end--;
    return text.slice(0, end).trim();
}

const COLUMNS = 12;

/** The cells of a line of a table. "\\|" is a sign inside a cell. */
function cells(line: string): string[] {
    const all = line.trim().replace(/\\\|/g, '\u0000').split('|').map((one) => one.replaceAll('\u0000', '|').trim());
    if (all[0] === '') all.shift();
    if (all.at(-1) === '') all.pop();
    return all;
}

/** The names of the columns, when a table begins here: a line with cells and below it one of strokes for each of them. */
function head(line: string, below: string | undefined): string[] | null {
    if (!line.includes('|') || !below?.includes('-') || below.length > LONGEST) return null;
    const names = cells(line);
    const strokes = cells(below);
    return names.length > 0 && names.length <= COLUMNS && names.length === strokes.length && strokes.every((one) => /^:?-+:?$/.test(one)) && (names.length > 1 || below.includes('|')) ? names : null;
}

export function read(text: string): Block[] {
    const all: Block[] = [];
    const lines = clean(text).split('\n');
    let words: string[] = [];
    let size = 0;
    const flush = () => {
        if (words.length) all.push({ kind: 'text', in: inline(words.join('\n')) });
        words = [];
        size = 0;
    };
    for (let n = 0; n < lines.length; n++) {
        const line = lines[n]!;
        let names: string[] | null;
        // Nobody writes such a line. It stays text, and nothing is looked for in it.
        if (line.length > LONGEST) {
            flush();
            for (let from = 0; from < line.length; from += LONGEST) all.push({ kind: 'text', in: [{ kind: 'text', text: line.slice(from, from + LONGEST) }] });
            continue;
        }
        const fence = line.match(/^\s*(`{3,}|~{3,})/)?.[1];
        const item = line.match(/^(\s*)(?:[-*+]|(\d{1,4})[.)])\s+(.*)$/);
        const title = /^ {0,3}#{1,6}\s/.test(line) ? bare(line.trimStart().replace(/^#+/, '')) : null;
        if (fence) {
            flush();
            const body: string[] = [];
            // While the answer is still coming the end is missing: then all of it is code.
            for (n++; n < lines.length && !(lines[n]!.trim().startsWith(fence) && !lines[n]!.trim().replaceAll(fence[0]!, '')); n++) body.push(lines[n]!);
            all.push({ kind: 'code', text: body.join('\n') });
        } else if (item) {
            flush();
            const last = all.at(-1);
            const level = Math.min(2, Math.floor(item[1]!.replaceAll('\t', '    ').length / 2));
            const ordered = item[2] !== undefined;
            // Every point keeps the number it was given, also when others stand between them.
            const one = { level, ...(ordered && { number: Number(item[2]) }), in: inline(item[3]!) };
            if (last?.kind === 'list' && (last.ordered === ordered || level > 0)) last.items.push(one);
            else all.push({ kind: 'list', ordered, start: Number(item[2] ?? 1), items: [one] });
        } else if ((names = head(line, lines[n + 1]))) {
            flush();
            const rows: Inline[][][] = [];
            for (n += 2; n < lines.length && lines[n]!.includes('|') && lines[n]!.length <= LONGEST; n++) {
                const row = cells(lines[n]!);
                rows.push(names.map((_, at) => inline(row[at] ?? '')));
            }
            n--;
            all.push({ kind: 'table', head: names.map((one) => inline(one)), rows });
        } else if (title !== null) {
            flush();
            all.push({ kind: 'title', in: inline(title) });
        } else if (/^\s*$/.test(line) || /^\s*([-*_])(?:\s*\1){2,}\s*$/.test(line)) flush();
        else {
            const last = all.at(-1);
            // A line that is moved in belongs to the point of the list above it.
            if (!words.length && last?.kind === 'list' && /^\s{2,}\S/.test(line)) last.items.at(-1)!.in.push({ kind: 'text', text: '\n' }, ...inline(line.trim()));
            else {
                if ((size += line.length) > LONGEST) flush();
                words.push(line.replace(/^\s{0,3}>\s?/, ''));
            }
        }
    }
    flush();
    return all;
}
