import { Button, Card, httpErrorToHuman, Input, PageContentBlock, PageHeading, Select, Spinner, Switch, TextArea, toast, useDebouncedCallback, useNavigationBlocker } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { createContext, type FormEvent, type ReactNode, useContext, useEffect, useId, useState } from 'react';
import { findServers, getState, saveState, type Settings, type State, test, type Tested } from './api';
import { useWords } from './words';
import { sure } from './step';

const services = ['anthropic', 'openai', 'ollama'] as const;
const KEY = ['helper', 'owner'];
const same = (one: unknown, other: unknown) => JSON.stringify(one) === JSON.stringify(other);
const origin = (address: string) => {
    try {
        return new URL(address).origin;
    } catch {
        return address;
    }
};

export default function Owner() {
    const { t, dir, ready } = useWords();
    const { data, error, isFetching, refetch } = useQuery({ queryKey: KEY, queryFn: getState, retry: false, refetchOnWindowFocus: false });
    return (
        <PageContentBlock title={ready ? t('title') : 'Helper'}>
            <div className='helpx-page helpx-owner' dir={dir}>
                {ready && <PageHeading title={t('title')} description={t('set_about')} />}
                {!ready || (!data && !error) ? (
                    <Spinner centered />
                ) : !data ? (
                    <Card>
                        <div className='helpx-problem' role='alert'>
                            <p>{httpErrorToHuman(error)}</p>
                            <Button isSecondary isLoading={isFetching} onClick={() => void refetch()}>{t('again')}</Button>
                        </div>
                    </Card>
                ) : (
                    <Form state={data} />
                )}
            </div>
        </PageContentBlock>
    );
}

/** What the panel refused, and at which field. Said there, and the page goes to it. */
const Wrong = createContext<{ field: string; text: string } | null>(null);

function Field({ label, htmlFor, hint, children }: { label: string; htmlFor: string; hint?: string; children: ReactNode }) {
    const wrong = useContext(Wrong);
    const here = wrong && htmlFor.endsWith(`-${wrong.field}`) ? wrong : null;
    useEffect(() => {
        const field = here && document.getElementById(htmlFor);
        if (!field) return;
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', `${htmlFor}-wrong`);
        field.closest('.helpx-set')?.scrollIntoView({ block: 'center' });
        field.focus({ preventScroll: true });
        return () => ['aria-invalid', 'aria-describedby'].forEach((name) => field.removeAttribute(name));
    }, [here, htmlFor]);
    return (
        <div className='helpx-set' data-wrong={here ? '' : undefined}>
            <label htmlFor={htmlFor}>{label}</label>
            {children}
            {here && <p id={`${htmlFor}-wrong`} className='helpx-wrong helpx-pop' role='alert'><span className='helpx-dot' data-tone='bad' aria-hidden />{here.text}</p>}
            {hint && <p className='helpx-quiet helpx-small'>{hint}</p>}
        </div>
    );
}

/** The first thing the panel refused, with its field. "patterns.3" is about the field of all patterns. */
function refused(problem: unknown): { field: string; text: string } | null {
    const one = (problem as { response?: { data?: { errors?: { detail?: string; meta?: { source_field?: string } }[] } } } | null)?.response?.data?.errors?.[0];
    return one?.detail && one.meta?.source_field ? { field: one.meta.source_field.split('.')[0]!, text: one.detail } : null;
}
const fields = ['address', 'model', 'key', 'tokens', 'context', 'patterns', 'extra', 'per_person', 'per_server', 'per_day', 'per_month', 'at_once', 'keep_days', 'price_in', 'price_out', 'currency', 'tokens_person', 'cost_person'];

/** Whether an address is one of a private network, as far as that can be told by reading it. */
function near(address: string): boolean {
    try {
        const host = new URL(address).hostname.replace(/^\[|\]$/g, '');
        return /^(?:10|127|192\.168|172\.(?:1[6-9]|2\d|3[01])|100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7]))\./.test(host) || /^(?:::1$|f[cd]|fe80)/.test(host) || /(?:^localhost|\.(?:local|lan|home|internal|localhost))$/.test(host) || !/[.:]/.test(host);
    } catch {
        return false;
    }
}

function Form({ state }: { state: State }) {
    const { t, locale } = useWords();
    const id = useId();
    const client = useQueryClient();
    const [now, setNow] = useState<Settings>(state.settings);
    // As it is typed: an empty line in the middle must not jump away.
    const [patterns, setPatterns] = useState(state.settings.patterns.join('\n'));
    const [key, setKey] = useState('');
    const [another, setAnother] = useState(false);
    const [forget, setForget] = useState(false);
    const [wrong, setWrong] = useState<{ field: string; text: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [testing, setTesting] = useState(false);
    const [tested, setTested] = useState<Tested | null>(null);
    const [search, setSearch] = useState('');
    const look = useDebouncedCallback(setSearch, 250);
    const { data: servers } = useQuery({ queryKey: [...KEY, 'servers', search], queryFn: () => findServers(search), staleTime: 30_000 });

    const saved = state.settings;
    const wanted = { ...now, patterns: patterns.split('\n').map((one) => one.trim()).filter(Boolean) };
    const dirty = !same(wanted, saved) || key !== '' || forget;
    useNavigationBlocker(dirty, { confirm: sure(t('leave')) });
    const set = (some: Partial<Settings>) => {
        // The sentence goes when its field changes.
        if (wrong && wrong.field in some) setWrong(null);
        setNow({ ...now, ...some });
    };
    const number = (name: 'per_person' | 'per_server' | 'per_day' | 'per_month' | 'at_once' | 'keep_days' | 'tokens' | 'context', label: string, hint?: string) => (
        <Field label={label} htmlFor={`${id}-${name}`} {...(hint ? { hint } : {})}>
            <Input id={`${id}-${name}`} type='number' inputMode='numeric' min={1} max={name === 'at_once' ? 4 : undefined} value={Number.isNaN(now[name]) ? '' : now[name]} onChange={({ target }) => set({ [name]: target.value === '' ? Number.NaN : Number(target.value) })} />
        </Field>
    );
    const money = (name: 'price_in' | 'price_out' | 'cost_person', label: string, hint?: string) => (
        <Field label={label} htmlFor={`${id}-${name}`} {...(hint ? { hint } : {})}>
            <Input id={`${id}-${name}`} inputMode='decimal' dir='ltr' maxLength={13} value={now[name]} onChange={({ target }) => set({ [name]: target.value.replace(',', '.').trim() })} />
        </Field>
    );
    const moved = state.key && (now.service !== saved.service || origin(now.address) !== origin(saved.address));
    const hasKey = state.key && !moved && !forget;
    const names = { anthropic: [t('s_anthropic'), t('s_anthropic_text')], openai: [t('s_openai'), t('s_openai_text')], ollama: [t('s_ollama'), t('s_ollama_text')] } as const;
    const choose = (service: string) => {
        setTested(null);
        const back = service === saved.service;
        set({ service, address: back ? saved.address : service === 'anthropic' ? 'https://api.anthropic.com' : '', own: back ? saved.own : false, model: back ? saved.model : service === 'anthropic' ? 'claude-opus-5-6' : '' });
    };
    const save = async (event: FormEvent) => {
        event.preventDefault();
        setWrong(null);
        setBusy(true);
        try {
            const next = await saveState(wanted, key, forget);
            client.setQueryData(KEY, next);
            setNow(next.settings);
            setPatterns(next.settings.patterns.join('\n'));
            setKey('');
            setAnother(false);
            setForget(false);
            setTested(null);
            void client.invalidateQueries({ queryKey: ['helper'], predicate: ({ queryKey }) => queryKey[1] !== 'owner' });
            toast.success(t('saved'));
        } catch (problem) {
            const at = refused(problem);
            if (at && fields.includes(at.field)) setWrong(at);
            else toast.error(httpErrorToHuman(problem));
        } finally {
            setBusy(false);
        }
    };
    const tryIt = async () => {
        setTesting(true);
        setTested(null);
        try {
            setTested(await test());
        } catch (problem) {
            setTested({ fine: false, text: httpErrorToHuman(problem), detail: '' });
        } finally {
            setTesting(false);
        }
    };
    const count = new Intl.NumberFormat(locale);
    // By the saved prices, as the numbers of the panel are.
    const priced = Number(saved.price_in) > 0 || Number(saved.price_out) > 0;
    const sum = (value: number) => {
        const small = value > 0 && value < 0.01;
        return `${small ? '< ' : ''}${new Intl.NumberFormat(locale, { style: 'currency', currency: saved.currency, currencyDisplay: 'code' }).format(small ? 0.01 : value)}`;
    };
    const options = [...now.servers, ...(servers ?? []).filter((one) => !now.servers.some((other) => other.id === one.id))];

    return (
        <Wrong.Provider value={wrong}>
        <form className='helpx-form' onSubmit={(event) => void save(event)} noValidate>
            <Card className='helpx-rise'>
                <Switch controlPosition='end' label={t('on')} description={t('on_text')} checked={now.on} onChange={(on) => set({ on })} />
            </Card>
            <Card title={t('service')}>
                <div className='helpx-sets'>
                    <div className='helpx-services' role='radiogroup' aria-label={t('service')}>
                        {services.map((one) => (
                            <label key={one} data-on={now.service === one || undefined}>
                                <input type='radio' name={`${id}-service`} checked={now.service === one} onChange={() => choose(one)} />
                                <strong>{names[one][0]}</strong>
                                <span className='helpx-quiet helpx-small'>{names[one][1]}</span>
                            </label>
                        ))}
                    </div>
                    {now.service && (
                        <div className='helpx-sets helpx-rise' key={now.service}>
                            <div className='helpx-two'>
                                <Field label={t('address')} htmlFor={`${id}-address`} {...(now.service === 'anthropic' ? {} : { hint: now.service === 'ollama' ? t('address_ollama', { example: 'http://192.168.1.20:11434' }) : t('address_openai') })}>
                                    <Input id={`${id}-address`} dir='ltr' inputMode='url' autoComplete='off' spellCheck={false} value={now.address} onChange={({ target }) => set({ address: target.value.trim() })} />
                                </Field>
                                <Field label={t('model')} htmlFor={`${id}-model`} hint={now.service === 'anthropic' ? t('model_anthropic') : t('model_other')}>
                                    <Input id={`${id}-model`} dir='ltr' autoComplete='off' spellCheck={false} value={now.model} onChange={({ target }) => set({ model: target.value.trim() })} />
                                </Field>
                            </div>
                            {now.service !== 'anthropic' && <Switch controlPosition='end' label={t('own')} description={t('own_text')} checked={now.own} onChange={(own) => { if (wrong?.field === 'address') setWrong(null); set({ own }); }} />}
                            {now.service !== 'anthropic' && !now.own && near(now.address) && <p className='helpx-warning'><span className='helpx-dot' data-tone='wait' aria-hidden />{t('own_private')}</p>}
                            {hasKey && !another ? (
                                <div className='helpx-set'>
                                    <span className='helpx-label'>{t('key')}</span>
                                    <p>{t('key_is_set')}</p>
                                    <div className='helpx-buttons'>
                                        <Button size='small' isSecondary onClick={() => setAnother(true)}>{t('key_change')}</Button>
                                        <Button size='small' isSecondary onClick={() => setForget(true)}>{t('key_forget')}</Button>
                                    </div>
                                </div>
                            ) : (
                                <Field label={t('key')} htmlFor={`${id}-key`} hint={`${now.service === 'anthropic' ? '' : `${t('key_optional')} `}${t('key_text')}`}>
                                    <Input id={`${id}-key`} type='password' dir='ltr' autoComplete='new-password' value={key} onChange={({ target }) => { if (wrong?.field === 'key') setWrong(null); setKey(target.value.trim()); }} />
                                    {moved && <p className='helpx-warning'><span className='helpx-dot' data-tone='wait' aria-hidden />{t('key_moved')}</p>}
                                </Field>
                            )}
                            <div className='helpx-two'>
                                {number('tokens', t('tokens'), t('tokens_text'))}
                                {now.service === 'ollama' && number('context', t('context'), t('context_text'))}
                            </div>
                            <div className='helpx-test'>
                                <Button isSecondary isLoading={testing} disabled={dirty || !state.ready} onClick={() => void tryIt()}>{t('test')}</Button>
                                <p className='helpx-quiet helpx-small'>{dirty || !state.ready ? t('save_first') : t('test_text')}</p>
                            </div>
                            {tested && (
                                <div className='helpx-tested helpx-pop' role='status'>
                                    <p className='helpx-state'><span className='helpx-dot' data-tone={tested.fine ? 'good' : 'bad'} aria-hidden />{tested.text}</p>
                                    {tested.detail && <code dir='ltr' className='helpx-quiet'>{tested.detail}</code>}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </Card>
            <Card title={t('see')}>
                <div className='helpx-sets'>
                    <p className='helpx-quiet'>{t('see_text')}</p>
                    <Switch controlPosition='end' label={t('look_console')} checked={now.console} onChange={(console) => set({ console })} />
                    <Switch controlPosition='end' label={t('look_startup')} checked={now.startup} onChange={(startup) => set({ startup })} />
                    <Switch controlPosition='end' label={t('look_files')} checked={now.files} onChange={(files) => set({ files })} />
                    {now.files && (
                        <Field label={t('patterns')} htmlFor={`${id}-patterns`} hint={t('patterns_text')}>
                            <TextArea id={`${id}-patterns`} dir='ltr' rows={6} spellCheck={false} value={patterns} onChange={({ target }) => { if (wrong?.field === 'patterns') setWrong(null); setPatterns(target.value); }} />
                        </Field>
                    )}
                    <Switch controlPosition='end' label={t('changes')} description={t('changes_text')} checked={now.changes} onChange={(changes) => set({ changes })} />
                </div>
            </Card>
            <Card title={t('who_title')}>
                <div className='helpx-two'>
                    <Field label={t('who')} htmlFor={`${id}-who`}>
                        <Select id={`${id}-who`} value={now.who} onChange={(who) => set({ who: String(who) })} options={[{ value: 'right', label: t('who_right') }, { value: 'owners', label: t('who_owners') }, { value: 'admins', label: t('who_admins') }]} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                    <Field label={t('servers')} htmlFor={`${id}-servers`}>
                        <Select multiple id={`${id}-servers`} value={now.servers.map((one) => one.id)} onChange={(all) => set({ servers: options.filter((one) => all.includes(one.id)) })} options={options.map((one) => ({ value: one.id, label: one.name, textLabel: one.name }))} onSearchChange={look} placeholder={t('servers_all')} searchPlaceholder={t('search')} emptyMessage={t('none_found')} />
                    </Field>
                </div>
            </Card>
            <Card title={t('speak')}>
                <div className='helpx-sets'>
                    <Switch controlPosition='end' label={t('own_language')} description={t('own_language_text')} checked={now.own_language} onChange={(own_language) => set({ own_language })} />
                    <Field label={t('extra')} htmlFor={`${id}-extra`} hint={t('extra_text')}>
                        <TextArea id={`${id}-extra`} rows={4} maxLength={4000} dir='auto' value={now.extra} onChange={({ target }) => set({ extra: target.value })} />
                    </Field>
                </div>
            </Card>
            <Card title={t('limits')}>
                <div className='helpx-sets'>
                    <table className='helpx-use'>
                        <thead><tr><td /><th scope='col'>{t('questions')}</th><th scope='col'>{t('tokens_in')}</th><th scope='col'>{t('tokens_out')}</th>{priced && <th scope='col'>{t('cost')}</th>}</tr></thead>
                        <tbody>
                            {(['today', 'month'] as const).map((one) => (
                                <tr key={one}><th scope='row'>{one === 'today' ? t('today') : t('month')}</th><td><bdi>{count.format(state.use[one].questions)}</bdi></td><td><bdi>{count.format(state.use[one].in)}</bdi></td><td><bdi>{count.format(state.use[one].out)}</bdi></td>{priced && <td><bdi>{sum(state.use[one].cost)}</bdi></td>}</tr>
                            ))}
                        </tbody>
                    </table>
                    {state.people.length > 0 && (
                        <details className='helpx-people'>
                            <summary>{t('people')}</summary>
                            <div className='helpx-people-list' tabIndex={0}>
                                <table className='helpx-use'>
                                    <thead><tr><td /><th scope='col'>{t('today')}</th><th scope='col'>{t('month')}</th></tr></thead>
                                    <tbody>
                                        {state.people.map((one, n) => (
                                            <tr key={n}>
                                                <th scope='row'><bdi>{one.name ?? t('person_gone')}</bdi></th>
                                                {[one.today, one.month].map((use, at) => <td key={at}><span>{t('used', { questions: count.format(use.questions), tokens: count.format(use.in + use.out) })}</span>{priced && <bdi className='helpx-quiet'>{sum(use.cost)}</bdi>}</td>)}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    )}
                    <p className='helpx-quiet helpx-small'>{t('limits_text')}</p>
                    <div className='helpx-two'>
                        {number('per_person', t('per_person'))}
                        {number('per_server', t('per_server'))}
                        {number('per_day', t('per_day'))}
                        {number('per_month', t('per_month'))}
                        {number('at_once', t('at_once'), t('at_once_text'))}
                        {number('keep_days', t('keep_days'))}
                    </div>
                    <h3>{t('cost_title')}</h3>
                    <p className='helpx-quiet helpx-small'>{t('cost_text')}</p>
                    <div className='helpx-two'>
                        {money('price_in', t('price_in'))}
                        {money('price_out', t('price_out'))}
                        <Field label={t('currency')} htmlFor={`${id}-currency`} hint={t('currency_text')}>
                            <Input id={`${id}-currency`} dir='ltr' maxLength={3} value={now.currency} onChange={({ target }) => set({ currency: target.value.toUpperCase() })} />
                        </Field>
                        {money('cost_person', t('cost_person'), t('no_limit'))}
                        <Field label={t('tokens_person')} htmlFor={`${id}-tokens_person`} hint={t('no_limit')}>
                            <Input id={`${id}-tokens_person`} type='number' inputMode='numeric' min={0} value={Number.isNaN(now.tokens_person) ? '' : now.tokens_person} onChange={({ target }) => set({ tokens_person: target.value === '' ? Number.NaN : Number(target.value) })} />
                        </Field>
                    </div>
                </div>
            </Card>
            <div className='helpx-save' data-dirty={dirty || undefined}>
                <p className='helpx-quiet'>{dirty ? t('unsaved') : ''}</p>
                <Button type='submit' isLoading={busy} disabled={!dirty}>{t('save')}</Button>
            </div>
        </form>
        </Wrong.Provider>
    );
}
