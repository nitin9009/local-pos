<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Counter sync (ADR 0038, ADR 0039)
|--------------------------------------------------------------------------
|
| page_size: the most rows one page of a pull sends, across all tables.
| push_max_entries: the most entries one pushed batch may carry.
| push_max_bytes: the largest pushed batch, in bytes; larger ones get 413.
| test_device: allows `sync:test-device` (ADR 0044), never in production.
| Set SYNC_TEST_DEVICE=true in staging's .env only while testing.
|
*/

return [
    'page_size' => (int) env('SYNC_PAGE_SIZE', 500),
    'push_max_entries' => (int) env('SYNC_PUSH_MAX_ENTRIES', 200),
    'push_max_bytes' => (int) env('SYNC_PUSH_MAX_BYTES', 1048576),
    'test_device' => (bool) env('SYNC_TEST_DEVICE', false),
];
