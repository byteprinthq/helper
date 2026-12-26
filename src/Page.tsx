import { Button, Card, Checkbox, Dialog, httpErrorToHuman, PageHeading, PanelLink, ServerContentBlock, Spinner, toast, useCurrentServerRequired, useCurrentUser, useServerResources, useNavigationBlocker } from '@pterodactyl/sdk';
import { type FormEvent, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import Answer from './Answer';
import Sent from './Sent';
import { type About, ask, type Finding, type Kind, type Message, refresh, remove, sentWith, type Step, stop, useAbout, useFinding, useTalk, wouldSend } from './api';
import Suggestion from './Suggestion';
import { barred, useWords } from './words';
import { useAddress, sure } from './step';
import { mark } from './mark';

export default function Page() {
    const { uuid } = useCurrentServerRequired().attributes;
    const { t, dir, ready } = useWords();
    const { data, error, isFetching, refetch } = useAbout(uuid);
    return (
        <ServerContentBlock title={ready ? t('title') : 'Helper'}>
            <div className='helpx-page' dir={dir}>
                {ready && <PageHeading title={t('title')} description={t('about')} />}
                {!ready || (!data && !error) ? (
                    <Spinner centered />
                ) : !data ? (
                    <Card>
                        <div className='helpx-problem' role='alert'>
                            <p>{httpErrorToHuman(error)}</p>
                            <Button isSecondary isLoading={isFetching} onClick={() => void refetch()}>{t('again')}</Button>
                        </div>
                    </Card>
                ) : data.closed && !data.talks.length ? (
                    <Closed why={data.closed} />
                ) : (
                    <Talks key={uuid} uuid={uuid} about={data} />
                )}
            </div>
        </ServerContentBlock>
    );
}

function Closed({ why }: { why: NonNullable<About['closed']> }) {
    const { t } = useWords();
    const admin = useCurrentUser()?.rootAdmin;
    return (
        <Card>
            <div className='helpx-closed'>
                <h2>{why === 'off' ? t('off_title') : why === 'not_here' ? t('not_here') : t('not_you')}</h2>
                {why === 'off' && <p className='helpx-quiet'>{t('off_text')}</p>}
                {why !== 'not_you' && admin && <PanelLink className='helpx-hint-link' destination={{ extension: 'helper', screen: 'owner' }}>{t('to_settings')}</PanelLink>}
            </div>
        </Card>
    );
}

/** Which conversation was open, so that a reload comes back to it. */
const kept = {
    get: (uuid: string): number | null => {
        try {
            return Number(sessionStorage.getItem(`helper:${uuid}`)) || null;
        } catch {
            return null;
        }
    },
    set: (uuid: string, id: number | null) => {
        try {
            if (id) sessionStorage.setItem(`helper:${uuid}`, String(id));
            else sessionStorage.removeItem(`helper:${uuid}`);
        } catch {
            // Private windows may refuse. Then a reload begins anew.
        }
    },
};

function Talks({ uuid, about }: { uuid: string; about: About }) {
    const { t, locale } = useWords();
    const [asked, go] = useAddress('talk');
    const [last] = useState(() => {
        const one = kept.get(uuid);
        return about.talks.some(({ id }) => id === one) ? one : null;
    });
    // One that has just begun is not in the list yet.
    const [begun, setBegun] = useState<number | null>(null);
    const known = (id: number) => id === begun || about.talks.some((one) => one.id === id);
    const open = !asked ? last : known(Number(asked)) ? Number(asked) : null;
    const [listed, setListed] = useState(false);
    const [streaming, setStreaming] = useState(false);
    const [waiting, setWaiting] = useState<string | null>(null);
    const [sure, setSure] = useState<number | 'all' | null>(null);
    const [deleting, setDeleting] = useState(false);
    const alive = useRef(true);
    const now = useRef(open);
    // The back button changes the conversation as well.
    useEffect(() => {
        now.current = open;
    }, [open]);
    const { data: talk, error, isFetching, refetch } = useTalk(uuid, open, streaming);
    useEffect(() => {
        alive.current = true;
        return () => void (alive.current = false);
    }, []);
    const pick = (id: number | null) => {
        now.current = id;
        setBegun(id);
        go(id === null ? 'new' : String(id));
        setListed(false);
        kept.set(uuid, id);
    };
    // From Logs: the question is about this finding until another conversation is chosen.
    const [logs, setLogs] = useState(() => new URLSearchParams(location.search).get('logs')?.slice(0, 64) ?? '');
    const { data: finding } = useFinding(uuid, about.closed ? '' : logs);
    const send = async (text: string, looks: Kind[]): Promise<boolean> => {
        const from = now.current;
        setStreaming(true);
        setWaiting(text);
        try {
            await ask(uuid, from, text, looks, finding?.id ?? null, (id) => {
                if (!alive.current) return;
                setWaiting(null);
                // Somebody who went to another conversation meanwhile stays there.
                if (now.current === from) pick(id);
            });
            return true;
        } catch (problem) {
            if (alive.current) toast.error(httpErrorToHuman(problem));
            void refresh(uuid);
            return false;
        } finally {
            if (alive.current) {
                setStreaming(false);
                setWaiting(null);
            }
        }
    };
    const away = async () => {
        setDeleting(true);
        try {
            await remove(uuid, sure === 'all' ? null : sure);
            if (sure === 'all' || sure === open) pick(null);
            setSure(null);
        } catch (problem) {
            toast.error(httpErrorToHuman(problem));
        } finally {
            setDeleting(false);
        }
    };
    const writing = talk?.messages.find((one) => one.state === 'writing');
    const date = new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

    return (
        <div className='helpx-columns'>
            <Card className='helpx-talk'>
                {open !== null && !talk ? (
                    error && !isFetching ? (
                        <div className='helpx-problem' role='alert'>
                            <p>{httpErrorToHuman(error)}</p>
                            <Button isSecondary onClick={() => void refetch()}>{t('again')}</Button>
                        </div>
                    ) : (
                        <Spinner centered />
                    )
                ) : talk ? (
                    <Messages uuid={uuid} talk={talk.id} messages={talk.messages} waiting={waiting}>
                        {(message) => talk.proposals.filter((one) => one.message === message.id).map((one) => <Suggestion key={one.id} uuid={uuid} talk={talk.id} proposal={one} />)}
                    </Messages>
                ) : waiting ? (
                    <div className='helpx-messages'><Mine text={waiting} /><Thinking /></div>
                ) : null}
                {about.closed ? (
                    <p className='helpx-quiet helpx-shut'>{about.closed === 'off' ? t('off_title') : about.closed === 'not_here' ? t('not_here') : t('not_you')}</p>
                ) : (
                    <Composer uuid={uuid} about={about} talk={open} finding={finding ?? null} onForget={() => setLogs('')} first={open === null && !waiting} busy={streaming || !!writing} onSend={send} onStop={writing ? () => void stop(uuid, writing.id).catch((problem) => toast.error(httpErrorToHuman(problem))) : undefined} />
                )}
            </Card>
            <aside className='helpx-side'>
                <Button isSecondary className='helpx-new' disabled={open === null} onClick={() => pick(null)}>{t('new')}</Button>
                <button type='button' className='helpx-more' aria-expanded={listed} onClick={() => setListed(!listed)}>{t('talks')} <bdi className='helpx-quiet'>{about.talks.length}</bdi></button>
                <div className='helpx-list' data-open={listed || undefined}>
                    <h2>{t('talks')}</h2>
                    {about.talks.length ? (
                        <>
                            <ul>
                                {about.talks.map((one) => (
                                    <li key={one.id} data-on={one.id === open || undefined}>
                                        <button type='button' className='helpx-row' aria-current={one.id === open || undefined} onClick={() => pick(one.id)}>
                                            <span className='helpx-own-way'>{one.title}</span>
                                            <time className='helpx-quiet' dateTime={one.at}>{date.format(new Date(one.at))}</time>
                                        </button>
                                        <button type='button' className='helpx-plain' onClick={() => setSure(one.id)} aria-label={`${t('delete')}: ${one.title}`}>{t('delete')}</button>
                                    </li>
                                ))}
                            </ul>
                            {about.talks.length > 1 && <button type='button' className='helpx-plain' onClick={() => setSure('all')}>{t('clear')}</button>}
                        </>
                    ) : (
                        <p className='helpx-quiet'>{t('no_talks')}</p>
                    )}
                    <p className='helpx-quiet helpx-small'>{t('kept', { count: about.days })}</p>
                </div>
            </aside>
            {sure !== null && <Sure title={sure === 'all' ? t('clear_sure') : t('delete_sure')} busy={deleting} onYes={() => void away()} onClose={() => setSure(null)} />}
        </div>
    );
}

function Sure({ title, busy, onYes, onClose }: { title: string; busy: boolean; onYes: () => void; onClose: () => void }) {
    const { t, dir } = useWords();
    return (
        <Dialog open onClose={onClose} title={title} description={t('delete_text')} preventExternalClose={busy} hideCloseIcon>
            <Dialog.Footer>
                <span ref={mark} hidden dir={dir} className='helpx-dialog' />
                <Button isSecondary disabled={busy} onClick={onClose}>{t('cancel')}</Button>
                <Button color='red' isLoading={busy} onClick={onYes}>{t('delete')}</Button>
            </Dialog.Footer>
        </Dialog>
    );
}

const Mine = ({ text }: { text: string }) => {
    const { t } = useWords();
    return <div className='helpx-mine helpx-rise'><span className='helpx-hidden'>{t('you')}: </span><p>{text}</p></div>;
};
const Thinking = () => {
    const { t } = useWords();
    return <p className='helpx-thinking' role='status'><span className='helpx-dot' data-tone='busy' aria-hidden />{t('thinking')}</p>;
};

/** The service was not reached at all, so the sentence itself does not say what to do. */
const AWAY = ['no_contact', 'no_certificate', 'address_unknown', 'address_private', 'address_https'];
/** What else only the owner of the panel can mend. */
const OWNERS = ['no_stream', 'redirect', 'wrong_key', 'no_money', 'forbidden', 'no_model', 'refused_request'];

/** Behind a problem: where to look for the owner, whom to tell for everybody else. */
function Whose({ reason, admin }: { reason: string; admin: boolean }) {
    const { t } = useWords();
    const away = AWAY.includes(reason);
    if (!away && !OWNERS.includes(reason)) return null;
    if (!admin) return away && <> {t('away_others')}</>;
    return <>{away && <> {t('away_owner')}</>} <PanelLink className='helpx-hint-link' destination={{ extension: 'helper', screen: 'owner' }}>{t('to_settings')}</PanelLink></>;
}

function Messages({ uuid, talk, messages, waiting, children }: { uuid: string; talk: number; messages: Message[]; waiting: string | null; children: (message: Message) => React.ReactNode }) {
    const { t } = useWords();
    const admin = useCurrentUser()?.rootAdmin;
    const end = useRef<HTMLDivElement>(null);
    const follows = useRef(true);
    // The page follows the answer until the person goes up to read, and again once they are back at its end.
    useEffect(() => {
        follows.current = true;
        let { scrollY: top } = window;
        let high = document.documentElement.scrollHeight;
        const watch = () => {
            const [now, tall] = [window.scrollY, document.documentElement.scrollHeight];
            // A page that got shorter goes up by itself.
            if (now < top - 1 && tall >= high) follows.current = false;
            else if (now > top && end.current && end.current.getBoundingClientRect().top < window.innerHeight) follows.current = true;
            [top, high] = [now, tall];
        };
        window.addEventListener('scroll', watch, { passive: true });
        return () => window.removeEventListener('scroll', watch);
    }, [uuid, talk]);
    const last = messages.at(-1);
    useLayoutEffect(() => {
        if (follows.current && last?.state === 'writing') end.current?.scrollIntoView({ block: 'nearest' });
    }, [last?.text, last?.steps.length, last?.state]);
    useEffect(() => {
        if (waiting) follows.current = true;
        if (waiting) end.current?.scrollIntoView({ block: 'end' });
    }, [waiting]);
    return (
        <div className='helpx-messages'>
            {messages.map((one) =>
                one.who === 'person' ? (
                    <Mine key={one.id} text={one.text} />
                ) : (
                    <article key={one.id} className='helpx-theirs' aria-label={t('title')} aria-busy={one.state === 'writing'}>
                        <Steps steps={one.steps.filter((step) => step.what !== 'barred')} />
                        {one.text && <Answer text={one.text} />}
                        {one.state === 'writing' && <Thinking />}
                        {children(one)}
                        {one.steps.filter((step) => step.what === 'barred').map((step) => <p key={step.name} className='helpx-state'><span className='helpx-dot' data-tone='wait' aria-hidden />{barred(t, step.name!)}</p>)}
                        {one.state === 'stopped' && <p className='helpx-quiet'>{t('stopped')}</p>}
                        {one.sent && one.state !== 'writing' && <Sent load={() => sentWith(uuid, one.id)}>{t('sent')}</Sent>}
                        {one.problem && <p className='helpx-failed' role='alert'><span className='helpx-dot' data-tone='bad' aria-hidden /><span>{one.problem}{one.reason && <Whose reason={one.reason} admin={!!admin} />}</span></p>}
                    </article>
                )
            )}
            {waiting && <><Mine text={waiting} /><Thinking /></>}
            <div ref={end} className='helpx-end' />
        </div>
    );
}

function Steps({ steps }: { steps: Step[] }) {
    const { t } = useWords();
    if (!steps.length) return null;
    const names: Record<string, string> = { state: t('step_state'), logs: t('step_logs'), console: t('step_console'), startup: t('step_startup'), files: t('step_files'), file: t('step_file') };
    const nos: Record<string, string> = { closed: t('no_closed'), gone: t('no_gone'), large: t('no_large'), binary: t('no_binary'), failed: t('no_failed'), much: t('no_much') };
    return (
        <ul className='helpx-steps'>
            {steps.map((one, n) => (
                <li key={n} className='helpx-rise'>
                    {one.what === 'files' && !one.name ? t('step_root') : names[one.what]} {one.name && <bdi>{one.name}</bdi>}
                    {one.no && <> ({nos[one.no] ?? nos.failed})</>}
                </li>
            ))}
        </ul>
    );
}

interface ComposerProps {
    uuid: string;
    about: About;
    talk: number | null;
    finding: Finding | null;
    onForget: () => void;
    first: boolean;
    busy: boolean;
    onSend: (text: string, looks: Kind[]) => Promise<boolean>;
    onStop: (() => void) | undefined;
}

function Composer({ uuid, about, talk, finding, onForget, first, busy, onSend, onStop }: ComposerProps) {
    const { t } = useWords();
    const id = useId();
    const [text, setText] = useState('');
    // What is typed stays while one looks at another conversation.
    useNavigationBlocker(text.trim() !== '', { confirm: ({ current, next }) => current.pathname === next.pathname || sure(t('leave'))() });
    const [without, setWithout] = useState<Kind[]>([]);
    const field = useRef<HTMLTextAreaElement>(null);
    const { data: state } = useServerResources(uuid, (one) => one.attributes.current_state);
    const looks = about.looks.filter((one) => !without.includes(one));
    const names = { console: t('look_console'), files: t('look_files'), startup: t('look_startup') };
    const empty = about.left < 1;
    const send = async (given: string) => {
        if (busy || empty || !given.trim()) return;
        setText('');
        if (!(await onSend(given.trim(), looks))) setText((now) => now || given);
        field.current?.focus({ preventScroll: true });
    };
    useLayoutEffect(() => {
        const one = field.current;
        if (!one) return;
        one.style.height = 'auto';
        one.style.height = `${Math.min(one.scrollHeight + 2, 220)}px`;
    }, [text]);
    // Questions that fit what the server does. They are shown once that is known, or after a moment without it, and stay then:
    // a card that turns into another one gets the press that was meant for the first.
    const [fits, setFits] = useState<string>();
    const known = state === 'offline' || state === 'running' || state === 'starting' || state === 'stopping';
    useEffect(() => {
        if (known) setFits((now) => now ?? state);
    }, [known, state]);
    useEffect(() => {
        const late = setTimeout(() => setFits((now) => now ?? 'unknown'), 2500);
        return () => clearTimeout(late);
    }, []);
    const ready = fits === 'offline' ? [t('q_why'), t('q_run'), t('q_settings')] : fits === 'running' ? [t('q_errors'), t('q_join'), t('q_slow'), t('q_settings')] : [t('q_errors'), t('q_settings')];
    const service = about.service!;
    const to = service.own ? t('goes_own') : service.kind === 'anthropic' && service.host === 'api.anthropic.com' ? 'Anthropic' : (service.host ?? '');

    const preview = <Sent text={t('would_text')} load={() => wouldSend(uuid, talk, text.trim(), looks, finding?.id ?? null)}>{t('would')}</Sent>;

    return (
        <form className='helpx-composer' data-first={first || undefined} onSubmit={(event: FormEvent) => { event.preventDefault(); void send(text); }}>
            {first && (
                <div className='helpx-first'>
                    <h2>{t('ask_title')}</h2>
                    <p className='helpx-quiet'>{t('ask_text')}</p>
                    <div className='helpx-ready' data-waits={fits || finding ? undefined : ''}>
                        {(finding ? [t('q_finding'), t('q_mend')] : ready).map((one) => <button key={one} type='button' disabled={empty} onClick={() => void send(one)}>{one}</button>)}
                    </div>
                </div>
            )}
            {finding && (
                <p className='helpx-finding helpx-rise'>
                    <span><span className='helpx-dot' data-tone={finding.level === 'stop' ? 'bad' : 'wait'} aria-hidden />{t('finding')} <b>{finding.title}</b></span>
                    <button type='button' className='helpx-plain' onClick={onForget}>{t('finding_forget')}</button>
                </p>
            )}
            <div className='helpx-field'>
                <label htmlFor={`${id}-text`} className='helpx-hidden'>{t('placeholder')}</label>
                <textarea
                    ref={field}
                    id={`${id}-text`}
                    rows={1}
                    maxLength={4000}
                    value={text}
                    placeholder={t('placeholder')}
                    onChange={({ target }) => setText(target.value)}
                    onKeyDown={(event) => {
                        // On a phone Enter makes a new line, there is a button to send.
                        if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing && matchMedia('(pointer: fine)').matches) {
                            event.preventDefault();
                            void send(text);
                        }
                    }}
                />
                {busy ? <Button isSecondary disabled={!onStop} onClick={onStop}>{t('stop')}</Button> : <Button type='submit' disabled={empty || !text.trim()}>{t('send')}</Button>}
            </div>
            {about.looks.length > 0 && (
                <fieldset className='helpx-looks'>
                    <legend>{t('look_at')}</legend>
                    {about.looks.map((one) => (
                        <label key={one} htmlFor={`${id}-${one}`}>
                            <Checkbox id={`${id}-${one}`} checked={!without.includes(one)} onChange={(on) => setWithout(on ? without.filter((other) => other !== one) : [...without, one])} />
                            {names[one]}
                        </label>
                    ))}
                </fieldset>
            )}
            {first && <p className='helpx-quiet helpx-small'>{t('goes_service', { to, model: service.model })} {preview}</p>}
            {empty && about.limit && <p className='helpx-state' role='status'><span className='helpx-dot' data-tone='wait' aria-hidden />{about.limit}</p>}
            <p className='helpx-quiet helpx-small'>{t('can_be_wrong')} {about.today ? t('plan_today', { used: about.today.used, most: about.today.most }) : !empty && about.left <= 10 && t('left', { count: about.left })}</p>
        </form>
    );
}
