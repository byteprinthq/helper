import './styles.css';
import { definePterodactylExtension, useCurrentServer } from '@pterodactyl/sdk';
import Hint from './Hint';
import { useOpen } from './plans';

/** Not on the console where the extension is closed for the server. */
function OnConsole() {
    return useOpen('helper', useCurrentServer()) ? <Hint /> : null;
}

export default definePterodactylExtension({
    setup({ screens, slots }) {
        screens.register('main', () => import('./Page'), { visible: ({ server }) => useOpen('helper', server) });
        screens.register('owner', () => import('./Owner'));
        slots.register('server.console.before', OnConsole);
    },
});
