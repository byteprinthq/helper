import { http, queryClient } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

export type Kind = 'console' | 'files' | 'startup';
export interface TalkRow {
    id: number;
    title: string;
    at: string;
}
export interface About {
    closed: 'off' | 'not_here' | 'not_you' | null;
    service: { kind: string; own: boolean; host: string | null; model: string } | null;
    looks: Kind[];
    changes: boolean;
    left: number;
    limit: string | null;
    /** Questions of today for this server, where its plan sets a number. */
    today: { used: number; most: number } | null;
    days: number;
    talks: TalkRow[];
}
export interface Step {
    what: 'barred' | 'state' | 'logs' | 'console' | 'startup' | 'files' | 'file';
    name?: string;
    no?: string;
}
export interface Message {
    id: number;
    who: 'person' | 'model';
    text: string;
    steps: Step[];
    state: 'writing' | 'done' | 'stopped' | 'failed';
    /** Whether it can be shown what went to the service. */
    sent: boolean;
    problem: string | null;
    reason: string | null;
    at: string;
}
/** A line as it is drawn: text, and marks for what cannot be seen. */
export type Drawn = ([string] | [string, true])[];
export interface Hunk {
    line: number;
    before: Drawn[];
    after: Drawn[];
    /** Lines around it that stay as they are. */
    above: Drawn[];
    below: Drawn[];
}
export interface Proposal {
    id: number;
    message: number;
    kind: 'file' | 'command' | 'power';
    why: string;
    path: string | null;
    hunks: Hunk[];
    command: Drawn | null;
    signal: 'start' | 'restart' | null;
    warn: ('players' | 'rights' | 'join' | 'world' | 'check' | 'link' | 'signs')[];
    state: 'open' | 'old' | 'running' | 'done' | 'undone';
    can: boolean;
    undo: boolean;
    ran_at: string | null;
}
/** What went to the service, or would go. */
export interface Sent {
    model: string;
    tools: string[];
    parts: { who: 'rules' | 'person' | 'model' | 'looks'; text: string }[];
}
/** Something the extension Logs found. */
export interface Finding {
    id: string;
    title: string;
    level: string;
}
export interface Talk {
    id: number;
    title: string;
    messages: Message[];
    proposals: Proposal[];
}

const base = (uuid: string) => `/api/client/servers/${uuid}/extensions/helper`;
const aboutKey = (uuid: string) => ['helper', uuid, 'about'];
const talkKey = (uuid: string, id: number | null) => ['helper', uuid, 'talk', id];

export const useAbout = (uuid: string, on = true) => useQuery({ queryKey: aboutKey(uuid), queryFn: async () => (await http.get<About>(base(uuid))).data, enabled: on, retry: false });

export const useTalk = (uuid: string, id: number | null, streaming: boolean) =>
    useQuery({
        queryKey: talkKey(uuid, id),
        queryFn: async () => (await http.get<Talk>(`${base(uuid)}/talks/${id}`)).data,
        enabled: id !== null && !streaming,
        retry: false,
        staleTime: 5000,
        // The page was loaded again or the connection broke while an answer is written: it goes on at the server.
        refetchInterval: ({ state }) => (!streaming && state.data?.messages.some((one) => one.state === 'writing') ? 1200 : false),
    });

export const useFinding = (uuid: string, id: string) =>
    useQuery({ queryKey: ['helper', uuid, 'finding', id], queryFn: async () => (await http.get<{ found: Finding | null }>(`${base(uuid)}/finding`, { params: { id } })).data.found, enabled: id !== '', retry: false, staleTime: 60_000 });
export const sentWith = async (uuid: string, message: number) => (await http.get<Sent>(`${base(uuid)}/messages/${message}/sent`)).data;
export const wouldSend = async (uuid: string, talk: number | null, text: string, looks: Kind[], logs: string | null) => (await http.post<Sent>(`${base(uuid)}/preview`, { text, talk, looks, logs }, { timeout: 60_000 })).data;

export const refresh = (uuid: string) => queryClient.invalidateQueries({ queryKey: aboutKey(uuid) });
const change = (uuid: string, id: number, how: (talk: Talk) => Talk) => queryClient.setQueryData<Talk>(talkKey(uuid, id), (talk) => talk && how(talk));

interface Line {
    talk?: TalkRow;
    question?: Message;
    answer?: Message;
    step?: Step;
    text?: string;
    proposal?: Proposal;
    end?: Message;
    left?: number;
    limit?: string | null;
}

/** Sends a question and puts what comes back into the talk, piece by piece. Resolves when the answer is whole or the connection is gone. */
export async function ask(uuid: string, talk: number | null, text: string, looks: Kind[], logs: string | null, onTalk: (id: number) => void): Promise<void> {
    let done = 0;
    let id = 0;
    let answer = 0;
    const take = (line: Line) => {
        if (line.talk && line.question && line.answer) {
            const { talk: row, question, answer: first } = line;
            id = row.id;
            answer = first.id;
            queryClient.setQueryData<Talk>(talkKey(uuid, id), (old) => ({ ...(old ?? { id, title: row.title, proposals: [], messages: [] }), messages: [...(old?.messages ?? []), question, first] }));
            queryClient.setQueryData<About>(aboutKey(uuid), (about) => about && { ...about, talks: [row, ...about.talks.filter((one) => one.id !== id)] });
            onTalk(id);
        }
        const mine = (how: (message: Message) => Message) => change(uuid, id, (old) => ({ ...old, messages: old.messages.map((one) => (one.id === answer ? how(one) : one)) }));
        if (line.step) mine((one) => ({ ...one, steps: [...one.steps, line.step!] }));
        if (line.text) mine((one) => ({ ...one, text: one.text + line.text }));
        if (line.proposal) change(uuid, id, (old) => ({ ...old, proposals: [...old.proposals, line.proposal!] }));
        if (line.end) {
            mine(() => line.end!);
            queryClient.setQueryData<About>(aboutKey(uuid), (about) => about && { ...about, left: line.left ?? about.left, limit: line.limit ?? null });
        }
    };
    const read = (all: unknown) => {
        if (typeof all !== 'string') return;
        const end = all.lastIndexOf('\n');
        if (end < done) return;
        const lines = all.slice(done, end).split('\n');
        done = end + 1;
        // Several words of one packet become one change of the page.
        let words = '';
        const flush = () => {
            if (words) take({ text: words });
            words = '';
        };
        for (const one of lines) {
            if (!one.trim()) continue;
            const line = JSON.parse(one) as Line;
            if (line.text) words += line.text;
            else {
                flush();
                take(line);
            }
        }
        flush();
    };
    try {
        const { data } = await http.post<string>(`${base(uuid)}/ask`, { text, talk, looks, logs }, {
            timeout: 0,
            responseType: 'text',
            transformResponse: [(all: unknown) => all],
            onDownloadProgress: ({ event }) => {
                const request = (event as ProgressEvent | undefined)?.target as XMLHttpRequest | undefined;
                if (request?.status === 200) read(request.responseText);
            },
        });
        read(data);
    } catch (problem) {
        // Before the first line it is a no, after it the answer goes on without us.
        if (!id) throw problem;
    }
}

export const stop = (uuid: string, message: number) => http.post(`${base(uuid)}/messages/${message}/stop`);
export async function press(uuid: string, talk: number, proposal: number, what: 'run' | 'undo'): Promise<void> {
    try {
        const { data } = await http.post<Proposal>(`${base(uuid)}/proposals/${proposal}/${what}`, {}, { timeout: 60_000 });
        change(uuid, talk, (old) => ({ ...old, proposals: old.proposals.map((one) => (one.id === proposal ? data : one)) }));
    } catch (problem) {
        void queryClient.invalidateQueries({ queryKey: talkKey(uuid, talk) });
        throw problem;
    }
}
export async function remove(uuid: string, talk: number | null): Promise<void> {
    await http.delete(`${base(uuid)}/talks${talk === null ? '' : `/${talk}`}`);
    await refresh(uuid);
}

export interface Settings {
    on: boolean;
    service: string;
    address: string;
    own: boolean;
    model: string;
    tokens: number;
    context: number;
    extra: string;
    own_language: boolean;
    who: string;
    servers: { id: string; name: string }[];
    console: boolean;
    files: boolean;
    startup: boolean;
    changes: boolean;
    patterns: string[];
    per_person: number;
    per_server: number;
    per_day: number;
    per_month: number;
    at_once: number;
    keep_days: number;
    /** Decimals with a point, as they are typed. */
    price_in: string;
    price_out: string;
    currency: string;
    tokens_person: number;
    cost_person: string;
}
export interface Use {
    questions: number;
    in: number;
    out: number;
    cost: number;
}
export interface Person {
    /** Null when the account is gone. */
    name: string | null;
    today: Use;
    month: Use;
}
export interface State {
    settings: Settings;
    key: boolean;
    ready: boolean;
    use: { today: Use; month: Use };
    people: Person[];
}
export interface Tested {
    fine: boolean;
    text: string;
    detail: string;
}
const admin = '/api/admin/extensions/helper';
export const getState = async () => (await http.get<State>(admin)).data;
export const saveState = async (settings: Settings, key: string, forget: boolean) =>
    (await http.put<State>(admin, { ...settings, servers: settings.servers.map((one) => one.id), key: key || null, forget })).data;
export const test = async () => (await http.post<Tested>(`${admin}/test`, {}, { timeout: 80_000 })).data;
export const findServers = async (search: string) => (await http.get<{ id: string; name: string }[]>(`${admin}/servers`, { params: { search } })).data;
