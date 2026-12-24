<?php

declare(strict_types=1);

namespace Helper;

/** Things a person should notice before a press. The words are the page's own, not the model's. */
final class Warn
{
    /** Everybody who plays is thrown out. */
    private const string PLAYERS = 'stop|end|exit|quit|restart|shutdown|server\.stop|kickall|kick\s+@[ae]';

    /** Somebody gets power over the game, or something runs in the name of somebody else or by a way around. */
    private const string RIGHTS = 'op|deop|lp|luckperms|pex|perm|permissions?|groupmanager|man(?:u|g)\w*|oxide\.\w+|c\.(?:grant|revoke|usergroup)|carbon\.\w+|ownerid|moderatorid|global\.(?:ownerid|moderatorid)|addadmin|setadmin|setaccesslevel|gamemode|defaultgamemode|gm|gm[csa0-3]|creative|sudo|su|rcon|rcon-cli|mrcon|function|script|eval|reload|debug|plugman|plugins?\s+(?:load|enable|disable|unload)|whitelist\s+add|allowlist\s+add';

    /** Who may join changes. */
    private const string JOIN = '(?:un)?(?:ban|ipban|banip|tempban|tempipban|mute|tempmute|jail)|ban-ip|pardon|pardon-ip|(?:global\.)?(?:un)?banid|kick|warn|(?:white|allow)list\s+(?:on|off|add|remove|reload)';

    /** The world, things of players, or how they are saved. A press for that cannot be taken back. */
    private const string WORLD = 'kill|killall|butcher|remove|fill|fillbiome|setblock|clone|clear|clearinventory|ci|gamerule|difficulty|data|summon|effect|item|loot|place|worldborder|save-off|save\.off|mv|multiverse|mvdelete|mvregen|rg|region|co|coreprotect|lagg|/set|/replace\w*|/regen|/cut|/undo|/redo|/move|/stack|/paste|/walls|/faces|wipe|reset|delete|drop|purge|destroywilddinos|del\w+|env\.\w+';

    /** What may stand before a command that is run by something else. */
    private const string BEFORE = '(?:(?:execute|minecraft:execute)\b.*?\brun\s+|.*\brun\s+/*(?:[\w.-]+:)?|(?:command|cmd|asconsole|console|do|then|as)\s+|(?:sudo|su|rcon|rcon-cli|mcrcon|mrcon)\s+(?:\S+\s+)*?(?:c:\s*)?["\']?)';

    /** Commands that only talk. What they say is no command, up to a sign that begins a new one. */
    private const string TALK = '(?:say|tell|msg|w|whisper|me|tellraw|title|broadcast|bc|help|\?|teammsg|tm|r|reply|list|note|motd)';

    /**
     * @param  array<string, mixed>  $data
     * @return list<string> players, rights, join, world, check, link
     */
    public static function of(string $kind, array $data): array
    {
        $new = $kind === 'file' ? implode("\n", array_merge(...array_column($data['hunks'], 'after'))) : (string) ($data['command'] ?? '');
        $old = $kind === 'file' ? implode("\n", array_merge(...array_column($data['hunks'], 'before'))) : '';
        $name = Path::name((string) ($data['path'] ?? ''));
        $runs = fn (string $what): bool => $kind === 'command' && self::runs($new, $what);

        return array_keys(array_filter([
            'players' => $kind === 'power' && $data['signal'] === 'restart' || $runs(self::PLAYERS),
            'rights' => $runs(self::RIGHTS)
                || $kind === 'file' && (preg_match('~^(?:ops|permissions?|admins?|users|groups|adminlist)\.\w+$~i', $name) === 1 || preg_match('~enable-rcon\s*=\s*true|function-permission-level|op-permission-level~i', $new) === 1),
            'join' => $runs(self::JOIN) || $kind === 'file' && preg_match('~^(?:banned-players|whitelist|allowlist|bans?|banlist)\.\w+$~i', $name) === 1,
            'world' => $runs(self::WORLD),
            // The game no longer checks who somebody is.
            'check' => preg_match('~online[-_]mode["\']?\s*[:=]\s*["\']?(?:false|off|no|0)\b|enforce-secure-profile\s*=\s*false|sv_lan\s+1|encryption\s+0|white-?list["\']?\s*[:=]\s*false|(?:white|allow)list\s+off~i', $new) === 1,
            // An address that was not there before.
            'link' => array_filter(self::links($new), fn (string $one): bool => ! in_array($one, self::links($old), true)) !== [],
        ]));
    }

    /** Whether one of the commands runs: by itself, in the name of somebody, behind a condition, or after another command. */
    private static function runs(string $command, string $what): bool
    {
        // "/op", "/ op", "//set": blanks and slashes at the start mean nothing, except for the two of the world tools.
        foreach (preg_split('~;|&&|\|\|?|\R~', $command) ?: [] as $one) {
            $one = trim($one);
            if (preg_match('~^[/\s]*(?:[\w.-]+:)?'.self::TALK.'\b~i', $one) === 1) {
                continue;
            }
            $bare = '~^(?:/(?=/))?[/\s"\']*(?:[\w.-]+:)?';
            if (preg_match($bare.'(?:'.self::BEFORE.'[/\s"\']*(?:[\w.-]+:)?){0,4}(?:'.str_replace('|/', '|', $what).')(?![\w-])~i', $one) !== 0) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function links(string $text): array
    {
        preg_match_all('~(?:https?|ftp|jdbc:\w+|mysql|redis)://[^\s"\'<>]+|\b(?:[a-z0-9-]+\.)+(?:com|net|org|io|gg|xyz|ru|cc|me|dev|app|top|site|online|info|eu|de|fr|uk)\b~i', $text, $found);

        return array_map(strtolower(...), $found[0]);
    }
}
