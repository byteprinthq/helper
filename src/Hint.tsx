import { PanelLink, useCurrentServer, usePanelLocation, useServerPermission, useServerResources } from '@pterodactyl/sdk';
import { useAbout } from './api';
import { useWords } from './words';

/** On the console of a server that is off: one quiet line that leads to the helper. */
export default function Hint() {
    const server = useCurrentServer();
    const may = useServerPermission('ext.helper.ask');
    // The panel keeps its console on every page of a server, hidden: nothing is asked there.
    const here = /^\/server\/[^/]+\/?$/.test(usePanelLocation().pathname);
    if (!server || !may || !here) return null;
    return <Line uuid={server.attributes.uuid} identifier={server.attributes.identifier} />;
}

function Line({ uuid, identifier }: { uuid: string; identifier: string }) {
    const { data: state } = useServerResources(uuid, (one) => one.attributes.current_state);
    const { data } = useAbout(uuid, state === 'offline');
    // The words are asked for when there is something to say, not on every page.
    return state === 'offline' && data && !data.closed ? <Said identifier={identifier} /> : null;
}

function Said({ identifier }: { identifier: string }) {
    const { t, dir, ready } = useWords();
    if (!ready) return null;
    return (
        <p className='helpx-hint helpx-rise' dir={dir}>
            <PanelLink className='helpx-hint-link' destination={{ extension: 'helper', screen: 'main', params: { id: identifier } }}>{t('console_ask')}</PanelLink>
        </p>
    );
}
