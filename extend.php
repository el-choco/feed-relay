<?php

use ElChoco\FeedRelay\AdminController;
use ElChoco\FeedRelay\RunCommand;
use ElChoco\FeedRelay\RssController;
use Flarum\Extend;

return [
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/dist/admin.js')->css(__DIR__.'/less/admin.less'),
    (new Extend\Routes('api'))
        ->get('/feed-relay/admin', 'el-choco.feed-relay.admin', AdminController::class)
        ->post('/feed-relay/admin', 'el-choco.feed-relay.action', AdminController::class),
    (new Extend\Routes('forum'))->get('/feed-relay/feeds/{id}.xml', 'el-choco.feed-relay.rss', RssController::class),
    (new Extend\Console())->command(RunCommand::class)
        ->schedule(RunCommand::class, fn ($event) => $event->everyMinute()->withoutOverlapping(10)),
    new Extend\Locales(__DIR__.'/locale'),
];
