<?php

declare(strict_types=1);

namespace Helper;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

final class HelperProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        $this->registerPermissions((string) trans('ext-helper::server.rights'), ['ask' => (string) trans('ext-helper::server.right_ask')]);
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->registerCommands([CleanCommand::class]);
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->call(CleanCommand::tidy(...))->hourlyAt(23)->when(CleanCommand::waits(...))->name('helper:clean')->withoutOverlapping(30));

        // By now the files are gone, so nothing of this extension is used in here.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier === 'helper') {
                foreach (['helpx_use', 'helpx_proposals', 'helpx_messages', 'helpx_talks'] as $table) {
                    Schema::dropIfExists($table);
                }
                DB::table('migrations')->where('migration', 'like', '%_helpx_%')->delete();
            }
        });

        // With a person or a server goes what was counted about them.
        foreach ([User::class, Server::class] as $model) {
            $model::deleted(static fn () => rescue(Count::forget(...)));
        }

        // The panel's activity page looks its lines up in its own language files.
        $loader = $this->app->make('translation.loader');
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
    }
}
