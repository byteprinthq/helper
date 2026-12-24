// node tests/markdown.test.mjs
import assert from 'node:assert/strict';
import { address, inline, plain, read } from '../src/markdown.ts';

const links = (text) => JSON.stringify(read(text)).match(/"kind":"link","href":"[^"]*"/g) ?? [];
assert.deepEqual(read('Hello **you** and `a <b>`'), [{ kind: 'text', in: [{ kind: 'text', text: 'Hello ' }, { kind: 'bold', in: [{ kind: 'text', text: 'you' }] }, { kind: 'text', text: ' and ' }, { kind: 'code', text: 'a <b>' }] }]);
// HTML is text, a picture is a link with its address, never loaded.
assert.deepEqual(read('<img src=x onerror=alert(1)>'), [{ kind: 'text', in: [{ kind: 'text', text: '<img src=x onerror=alert(1)>' }] }]);
assert.deepEqual(inline('![x](https://bad.example/p.png?secret=1)'), [{ kind: 'text', text: 'x (' }, { kind: 'link', href: 'https://bad.example/p.png?secret=1' }, { kind: 'text', text: ')' }]);
// A label never hides where a link goes.
assert.deepEqual(inline('[https://good.example](https://bad.example/)')[1], { kind: 'link', href: 'https://bad.example/' });
for (const bad of ['javascript:alert(1)', 'data:text/html,x', 'file:///etc/passwd', '//bad.example', '/panel/users', 'https://good.example@bad.example/', 'java\tscript:alert(1)', 'vbscript:x']) {
    assert.equal(address(bad), null, bad);
    assert.equal(links(`[press](${bad})`).filter((one) => !one.includes('good.example@')).length, 0, bad);
}
assert.equal(address('https://раураl.example/'), new URL('https://раураl.example/').href);
assert.ok(address('https://раураl.example/').includes('xn--'), 'look-alike letters are shown as what they are');
assert.deepEqual(inline('see https://a.example/x.'), [{ kind: 'text', text: 'see ' }, { kind: 'link', href: 'https://a.example/x' }, { kind: 'text', text: '.' }]);
assert.ok(!JSON.stringify(read('a\u202Eb\u200Bc\u0007')).match(/[\u202E\u200B\u0007]/));
// Lists, titles, code
assert.deepEqual(read('1. a\n2. b\n   - c\n\ntext').map((one) => one.kind), ['list', 'text']);
assert.equal(read('1. a\n\n```\nx\n```\n\n2. b').at(-1).start, 2);
assert.deepEqual(read('# T\ntext\n---\nmore').map((one) => one.kind), ['title', 'text', 'text']);
assert.deepEqual(read('```js\nlet a = "<b>";\n'), [{ kind: 'code', text: 'let a = "<b>";\n' }]);
assert.deepEqual(read('```\n**a**\n```\nb')[0], { kind: 'code', text: '**a**' });
assert.deepEqual(inline('max_players and a*b*c and 2 * 3 * 4'), [{ kind: 'text', text: 'max_players and a*b*c and 2 * 3 * 4' }]);
// A table, and points that keep their number.
assert.deepEqual(read('a:\n| A | `B` |\n|---|:-:|\n| 1 | x \\| y |\n| 2 |\n\nend').map((one) => [one.kind, one.head?.length, one.rows?.map((row) => row.map((cell) => cell.map((part) => part.text).join('')))]), [['text', undefined, undefined], ['table', 2, [['1', 'x | y'], ['2', '']]], ['text', undefined, undefined]]);
for (const text of ['a | b', 'a | b\n- c', '| a | b |\n|---|', '---\n---']) assert.ok(read(text).every((one) => one.kind !== 'table'), text);
assert.deepEqual(read('1. a\n2. b\n   - c\n   - d\n3. e')[0].items.map((one) => one.number), [1, 2, undefined, undefined, 3]);
// Nothing makes it slow.
const start = Date.now();
for (const one of ['*', '**', '`', '[', '![', '[a](', '- ', '  ', '**a', '#', 'https://']) read(one.repeat(20_000));
read(`${'['.repeat(5000)}x${']'.repeat(5000)}(`);
assert.ok(Date.now() - start < 3000, `${Date.now() - start} ms`);

// Only an address that carries nothing opens without a question.
for (const href of ['https://papermc.io/', 'https://docs.papermc.io/paper/getting-started', 'https://minecraft.wiki/w/Server.properties']) assert.ok(plain(href), href);
for (const href of ['https://a.example/?q=1', 'https://a.example/?', 'https://a.example/#x', 'http://a.example/', 'https://a.example:8443/x', 'https://a.example/%41', `https://a.example/${'x'.repeat(41)}`, `https://${'x'.repeat(30)}.example/`, 'https://a.b.c.d.e.f.example/', 'https://xn--rural-x2e.example/', `https://a.example${'/abcdef'.repeat(40)}`]) assert.ok(!plain(href), href);

// Titles, and no text that takes long.
assert.deepEqual(read('## Title ##'), [{ kind: 'title', in: [{ kind: 'text', text: 'Title' }] }]);
assert.deepEqual(read('#no title').map((one) => one.kind), ['text']);
assert.equal(read(`# ${'a'.repeat(5000)}`).map((one) => one.in[0].text).join('').length, 5002);
const slow = { 'heading with a gap': `# a${' '.repeat(90000)}x`, 'heading with signs': `# a${' #'.repeat(45000)}x`, heading: `# ${' '.repeat(99000)}x`, 'heading signs': `# ${'#'.repeat(99000)}x`, 'signs and blanks': `# ${'# '.repeat(49000)}x`, blanks: `${' '.repeat(99000)}x`, stars: '*a '.repeat(33000), 'more stars': '**a'.repeat(33000), ticks: '`'.repeat(99000), 'ticks and letters': '`a``'.repeat(25000), brackets: '['.repeat(99000), links: '[a](https://a '.repeat(7000), 'half links': '[a]( '.repeat(20000), list: `- ${' '.repeat(99000)}`, rule: `${'- '.repeat(49000)}x`, dots: `https://a.b/${'.'.repeat(90000)}x`, 'many lines': '**a\n'.repeat(25000), 'lines with ticks': '`a\n``b\n'.repeat(14000), table: `${'|'.repeat(90000)}\n${'|-'.repeat(45000)}|`, 'long table': `a|b\n-|-\n${'|'.repeat(3000)}\n`.repeat(30), 'half tables': '|a|b\n|-|-x\n'.repeat(9000), quote: '> '.repeat(49000), points: '- a\n  b\n'.repeat(12000), quotes: '[a](b "'.repeat(14000) };
for (const [name, text] of Object.entries(slow)) {
    const start = performance.now();
    read(text);
    const took = performance.now() - start;
    assert.ok(took < 400, `${name}: ${Math.round(took)} ms`);
}
console.log('markdown: fine');
