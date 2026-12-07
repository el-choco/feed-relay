<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema): void {
        $schema->table('feed_relay_sources', function (Blueprint $t): void {
            $t->string('kind', 12)->default('feed');
            $t->boolean('publish_enabled')->default(true);
            $t->boolean('export_enabled')->default(false);
        });
        $schema->create('feed_relay_snapshots', function (Blueprint $t): void {
            $t->unsignedInteger('source_id')->primary();
            $t->mediumText('payload');
            $t->dateTime('updated_at');
        });
    },
    'down' => function (Builder $schema): void {
        $schema->dropIfExists('feed_relay_snapshots');
        $schema->table('feed_relay_sources', fn (Blueprint $t) => $t->dropColumn(['kind', 'publish_enabled', 'export_enabled']));
    },
];
