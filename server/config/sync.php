<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Counter sync (ADR 0038)
|--------------------------------------------------------------------------
|
| page_size: the most rows one page of a pull sends, across all tables.
|
*/

return [
    'page_size' => (int) env('SYNC_PAGE_SIZE', 500),
];
