<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema): void {
        $schema->create('feed_relay_sources', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('title', 120);
            $t->text('url');
            $t->unsignedInteger('actor_id');
            $t->text('tags');
            $t->boolean('enabled')->default(false);
            $t->unsignedInteger('interval_minutes')->default(60);
            $t->unsignedInteger('batch_limit')->default(3);
            $t->unsignedInteger('excerpt_length')->default(800);
            $t->string('initial_mode', 10)->default('new');
            $t->dateTime('initialized_at')->nullable();
            $t->dateTime('last_checked_at')->nullable();
            $t->dateTime('next_check_at')->nullable()->index();
            $t->dateTime('locked_until')->nullable();
            $t->string('lock_token', 40)->nullable();
            $t->string('last_result', 100)->nullable();
            $t->dateTime('created_at');
            $t->dateTime('updated_at');
        });
        $schema->create('feed_relay_items', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('source_id')->index();
            $t->string('item_key', 64);
            $t->text('payload');
            $t->string('status', 12)->index();
            $t->unsignedInteger('discussion_id')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('published_at')->nullable();
            $t->unique(['source_id', 'item_key']);
        });
    },
    'down' => function (Builder $schema): void {
        $schema->dropIfExists('feed_relay_items');
        $schema->dropIfExists('feed_relay_sources');
    },
];
