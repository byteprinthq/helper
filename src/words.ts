import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { fill, short, type Texts } from './texts';

const NAME = 'ext-helper::ui';

const load = async (language: string): Promise<Texts> => {
    try {
        const { data } = await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } });
        return data[language]?.[NAME] ?? {};
    } catch {
        return {};
    }
};

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * With any language but English the panel asks for two languages in one request ("de+en"), and its own route refuses that.
 * Nothing is loaded then and people would read the names of the words. In that case they are asked for one language at a time.
 */
export function useWords() {
    const { t, locale, ready } = useExtensionTranslation('ui');
    const missing = t('title') === 'title';
    const language = short(locale);
    const { data } = useQuery({
        queryKey: ['ext', 'helper', 'words', language],
        queryFn: async () => ({ ...(await load('en')), ...(language === 'en' ? {} : await load(language)) }),
        // Not before the panel has tried.
        enabled: missing && ready,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const dir = ['ar', 'he', 'fa', 'ur'].includes(language) ? ('rtl' as const) : ('ltr' as const);
    // Until the words are there nothing is said, rather than their names.
    const own = (key: string, values?: Record<string, string | number>) => (data ? fill(data, key, values, locale) : '');
    return { locale, dir, ready: missing ? !!data : ready, t: missing ? own : t };
}

/** Whose turn it is when this person has no right to it. */
export const barred = (t: (key: string) => string, what: string): string => (what === 'file' ? t('barred_file') : what === 'command' ? t('barred_command') : what === 'start' ? t('barred_start') : t('barred_restart'));
