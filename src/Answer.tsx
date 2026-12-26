import { Button, Dialog } from '@pterodactyl/sdk';
import { Fragment, memo, useState } from 'react';
import { type Block, type Inline, plain, read } from './markdown';
import { useWords } from './words';
import { mark } from './mark';

const Words = ({ all }: { all: Inline[] }) =>
    all.map((one, n) => {
        if (one.kind === 'text') return <Fragment key={n}>{one.text}</Fragment>;
        if (one.kind === 'code') return <code key={n} className='helpx-code' dir='ltr'>{one.text}</code>;
        if (one.kind === 'link') return <Link key={n} href={one.href} />;
        return one.kind === 'bold' ? <strong key={n}><Words all={one.in} /></strong> : <em key={n}><Words all={one.in} /></em>;
    });

const NEW = { target: '_blank', rel: 'noopener noreferrer nofollow', dir: 'ltr' } as const;

/** The address stands there in full. When it could carry something out, it is shown again and asked for before it opens. */
function Link({ href }: { href: string }) {
    const { t, dir } = useWords();
    const [asked, setAsked] = useState(false);
    if (plain(href)) return <a className='helpx-link' href={href} {...NEW}>{href}</a>;
    // No address in the page itself: the middle key of a mouse or a menu would open it without the question.
    return (
        <>
            <button type='button' className='helpx-link' dir='ltr' onClick={() => setAsked(true)}>{href}</button>
            {asked && (
                <Dialog open onClose={() => setAsked(false)} title={t('link_title')} description={t('link_text')} hideCloseIcon>
                    <p className='helpx-block helpx-address' dir='ltr' tabIndex={0}>{href}</p>
                    <Dialog.Footer>
                        <span ref={mark} hidden dir={dir} className='helpx-dialog' />
                        <Button isSecondary onClick={() => setAsked(false)}>{t('cancel')}</Button>
                        <Button onClick={() => (window.open(href, '_blank', 'noopener,noreferrer'), setAsked(false))}>{t('link_open')}</Button>
                    </Dialog.Footer>
                </Dialog>
            )}
        </>
    );
}

function One({ block }: { block: Block }) {
    if (block.kind === 'code') return <pre className='helpx-block' dir='ltr' tabIndex={0}>{block.text}</pre>;
    if (block.kind === 'text') return <p><Words all={block.in} /></p>;
    if (block.kind === 'title') return <h3><Words all={block.in} /></h3>;
    if (block.kind === 'table') {
        return (
            <div className='helpx-table' tabIndex={0}>
                <table>
                    <thead><tr>{block.head.map((cell, n) => <th key={n} scope='col'><Words all={cell} /></th>)}</tr></thead>
                    <tbody>{block.rows.map((row, n) => <tr key={n}>{row.map((cell, at) => <td key={at}><Words all={cell} /></td>)}</tr>)}</tbody>
                </table>
            </div>
        );
    }
    const List = block.ordered ? 'ol' : 'ul';
    return (
        <List start={block.ordered ? block.start : undefined}>
            {block.items.map((item, n) => <li key={n} value={item.number} data-level={item.level || undefined} data-number={item.number !== undefined || undefined}><div><Words all={item.in} /></div></li>)}
        </List>
    );
}

/** An answer. Everything is put into the page as text; there is no way for HTML in here. */
export default memo(function Answer({ text }: { text: string }) {
    return <div className='helpx-answer'>{read(text).map((block, n) => <One key={n} block={block} />)}</div>;
});
