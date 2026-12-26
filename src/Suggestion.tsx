import { Button, httpErrorToHuman, toast } from '@pterodactyl/sdk';
import { useState } from 'react';
import { type Drawn, press, type Proposal } from './api';
import { barred, useWords } from './words';

/** What the helper would do. Everything that will happen stands here; only the button makes it happen. */
export default function Suggestion({ uuid, talk, proposal }: { uuid: string; talk: number; proposal: Proposal }) {
    const { t, locale } = useWords();
    const [busy, setBusy] = useState(false);
    const { kind, signal, state } = proposal;
    const go = async (what: 'run' | 'undo') => {
        setBusy(true);
        try {
            await press(uuid, talk, proposal.id, what);
        } catch (problem) {
            toast.error(httpErrorToHuman(problem));
        } finally {
            setBusy(false);
        }
    };
    const title = kind === 'file' ? t('p_file') : kind === 'command' ? t('p_command') : signal === 'start' ? t('p_start') : t('p_restart');
    const button = kind === 'file' ? t('b_file') : kind === 'command' ? t('b_command') : signal === 'start' ? t('b_start') : t('b_restart');
    const done = kind === 'file' ? t('done_file') : kind === 'command' ? t('done_command') : signal === 'start' ? t('done_start') : t('done_restart');
    const warnings = { players: t('warn_players'), rights: t('warn_rights'), join: t('warn_join'), world: t('warn_world'), check: t('warn_check'), link: t('warn_link'), signs: t('warn_signs') };
    const time = proposal.ran_at && new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit' }).format(new Date(proposal.ran_at));

    return (
        <section className='helpx-proposal helpx-rise' data-state={state} aria-label={`${title} ${proposal.path ?? ''}`}>
            <h4>{title} {proposal.path && <bdi className='helpx-path'>{proposal.path}</bdi>}</h4>
            {proposal.why && <p className='helpx-why'>{proposal.why}</p>}
            {proposal.hunks.map((hunk) => (
                <div key={hunk.line} className='helpx-hunk'>
                    <span className='helpx-line'>{t('line')} <bdi>{hunk.line}</bdi></span>
                    <Around lines={hunk.above} />
                    {hunk.before.length > 0 && <Lines label={t('was')} lines={hunk.before} other={hunk.after} kind='was' />}
                    {hunk.after.length > 0 && <Lines label={t('will')} lines={hunk.after} other={hunk.before} kind='will' />}
                    <Around lines={hunk.below} />
                </div>
            ))}
            {proposal.command && <pre className='helpx-block helpx-command' dir='ltr'><Line all={proposal.command} /></pre>}
            {(state === 'open' || state === 'running') && proposal.warn.map((one) => (
                <p key={one} className='helpx-warning'><span className='helpx-dot' data-tone='wait' aria-hidden />{warnings[one]}</p>
            ))}
            {state === 'open' && kind === 'power' && <p className='helpx-quiet'>{t('warn_power')}</p>}
            <div className='helpx-proposal-foot' role='status'>
                {state === 'open' && (proposal.can ? <Button size='small' isLoading={busy} onClick={() => void go('run')}>{button}</Button> : <p className='helpx-quiet'>{barred(t, kind === 'power' ? signal! : kind)}</p>)}
                {state === 'old' && <p className='helpx-quiet'>{t('old')}</p>}
                {state === 'running' && (
                    <>
                        <p className='helpx-state'><span className='helpx-dot' data-tone='wait' aria-hidden />{t('unclear')}</p>
                        {kind === 'file' && <Button size='small' isSecondary isLoading={busy} onClick={() => void go('run')}>{t('check')}</Button>}
                    </>
                )}
                {state === 'done' && (
                    <>
                        <p className='helpx-state helpx-pop'><span className='helpx-dot' data-tone='good' aria-hidden />{done} {time && <bdi className='helpx-quiet'>{time}</bdi>}</p>
                        {proposal.undo && <Button size='small' isSecondary isLoading={busy} onClick={() => void go('undo')}>{t('undo')}</Button>}
                    </>
                )}
                {state === 'undone' && <p className='helpx-state helpx-pop'><span className='helpx-dot' aria-hidden />{t('undone')}</p>}
            </div>
        </section>
    );
}

/** Sign by sign from left to right, whatever language it is: what is pressed is read in the order in which it is carried out. */
const Line = ({ all }: { all: Drawn }) => <span className='helpx-signs'>{all.map(([text, mark], n) => (mark ? <mark key={n}>{text}</mark> : text))}</span>;

/** What stays, so that one sees where the change is. */
const Around = ({ lines }: { lines: Drawn[] }) => lines.length > 0 && <div className='helpx-around' dir='ltr'>{lines.map((line, n) => <div key={n}>{line.length ? <Line all={line} /> : ' '}</div>)}</div>;

/** The piece of a line that is not in the other one, between what both begin and end with. Null when there is nothing to point at. */
function differs(line: Drawn, other: Drawn | undefined): [string, string, string] | null {
    if (line.length !== 1 || other?.length !== 1 || line[0]![1] || other[0]![1]) return null;
    const [one, two] = [[...line[0]![0]], [...other[0]![0]]];
    let from = 0;
    while (from < one.length && from < two.length && one[from] === two[from]) from++;
    let end = 0;
    while (end < one.length - from && end < two.length - from && one.at(-1 - end) === two.at(-1 - end)) end++;
    if (from + end === 0 || from + end === one.length) return null;
    return [one.slice(0, from).join(''), one.slice(from, one.length - end).join(''), one.slice(one.length - end).join('')];
}

function Lines({ label, lines, other, kind }: { label: string; lines: Drawn[]; other: Drawn[]; kind: 'was' | 'will' }) {
    const Tag = kind === 'was' ? 'del' : 'ins';
    return (
        <div className='helpx-lines' data-kind={kind}>
            <span>{label}</span>
            <div dir='ltr'>{lines.map((line, n) => {
                const piece = lines.length === other.length ? differs(line, other[n]) : null;
                return <Tag key={n}>{piece ? <span className='helpx-signs'>{piece[0]}<b>{piece[1]}</b>{piece[2]}</span> : line.length ? <Line all={line} /> : ' '}</Tag>;
            })}</div>
        </div>
    );
}
