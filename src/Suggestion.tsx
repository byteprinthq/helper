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
                    {hunk.before.length > 0 && <Lines label={t('was')} lines={hunk.before} kind='was' />}
                    {hunk.after.length > 0 && <Lines label={t('will')} lines={hunk.after} kind='will' />}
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

function Lines({ label, lines, kind }: { label: string; lines: Drawn[]; kind: 'was' | 'will' }) {
    const Tag = kind === 'was' ? 'del' : 'ins';
    return (
        <div className='helpx-lines' data-kind={kind}>
            <span>{label}</span>
            <div dir='ltr'>{lines.map((line, n) => <Tag key={n}>{line.length ? <Line all={line} /> : ' '}</Tag>)}</div>
        </div>
    );
}
