import { Button, Dialog, httpErrorToHuman, Spinner } from '@pterodactyl/sdk';
import { useState } from 'react';
import type { Sent as All } from './api';
import { useWords } from './words';
import { mark } from './mark';

/** A press that shows, word by word, what went to the service, or what would go. It is asked for only then. */
export default function Sent({ load, text, children }: { load: () => Promise<All>; text?: string; children: string }) {
    const { t, dir } = useWords();
    const [open, setOpen] = useState(false);
    const [all, setAll] = useState<All | null>(null);
    const [error, setError] = useState('');
    const look = () => {
        setOpen(true);
        setAll(null);
        setError('');
        load().then(setAll, (problem) => setError(httpErrorToHuman(problem)));
    };
    const who = { rules: t('part_rules'), person: t('part_person'), model: t('part_model'), looks: t('part_looks') };
    return (
        <>
            <button type='button' className='helpx-plain helpx-sent' onClick={look}>{children}</button>
            {open && (
                <Dialog open onClose={() => setOpen(false)} title={children} description={text ?? t('sent_text')} hideCloseIcon>
                    {error ? <p className='helpx-failed' role='alert'><span className='helpx-dot' data-tone='bad' aria-hidden />{error}</p> : !all ? <Spinner centered /> : (
                        <div className='helpx-parts' dir={dir}>
                            {all.parts.map((one, n) => (
                                // The person's own part first in sight: the rules are long and the same every time.
                                <details key={n} open={one.who === 'person'}>
                                    <summary>{who[one.who]}{one.who === 'looks' && <> <bdi className='helpx-quiet'>{/^<material from="([^"]*)"/.exec(one.text)?.[1] || t('look_files')}</bdi></>}</summary>
                                    <pre className='helpx-block' dir='ltr' tabIndex={0}>{one.text}</pre>
                                </details>
                            ))}
                            {all.tools.length > 0 && <p className='helpx-quiet helpx-small'>{t('part_tools')} <bdi>{all.tools.join(', ')}</bdi></p>}
                        </div>
                    )}
                    <Dialog.Footer>
                        <span ref={mark} hidden dir={dir} className='helpx-dialog' />
                        <Button isSecondary onClick={() => setOpen(false)}>{t('close')}</Button>
                    </Dialog.Footer>
                </Dialog>
            )}
        </>
    );
}
