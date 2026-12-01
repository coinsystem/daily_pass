<?php

$directory = getenv('APP_ROLE') === 'service' ? 'service' : 'platform-mock';
return [
    'migrations_paths' => ['DailyMigrations' => __DIR__.'/'.$directory.'/migrations'],
    'all_or_nothing' => true,
];
