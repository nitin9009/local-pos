<?php

declare(strict_types=1);

use App\Models\SalesInvoicePayment;
use App\Sales\Payment;
use App\Sync\Push\DeviceBillData;
use App\Sync\Push\DeviceBillFigureCheck;
use App\Sync\Push\DeviceNoteData;
use App\Sync\Push\DeviceNoteFigureCheck;
use Tests\TestCase;

/*
 * The counter app's own exchange entry (A7-2a, ADR 0047 §18), recorded in
 * tests/Fixtures/sync/exchange-entry.json by the app's
 * store::exchanges tests, which fail whenever the app saves anything
 * else. The server reads it here with the classes that read a pushed
 * entry (DeviceBillData, DeviceNoteData) and the checks that hold one
 * whose figures don't add up, so the PC and the server are held to one
 * entry: the returned bill, then the note that carries its new bill.
 * DeviceNotePostingTest posts exchanges of this shape.
 */

// The app, for translated refusals; no database.
uses(TestCase::class);

/**
 * @return array{returned: array<string, mixed>, note: array<string, mixed>}
 */
function exchangeEntry(): array
{
    /** @var array{returned: array<string, mixed>, note: array<string, mixed>} $fixture */
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/sync/exchange-entry.json'), true, 64, JSON_THROW_ON_ERROR);

    return $fixture;
}

it('reads the counter app’s returned bill as a bill it posts as printed', function () {
    $bill = DeviceBillData::from(exchangeEntry()['returned']);

    expect($bill->bill->number)->toBe('P1/2627/00001')
        ->and($bill->totalPaise)->toBe(11_800)
        ->and($bill->cashPaise())->toBe(11_800)
        ->and(DeviceBillFigureCheck::problems($bill))->toBe([]);
});

it('reads the counter app’s exchange as one entry: the note, then the new bill it pays part of', function () {
    $entry = exchangeEntry();
    $note = DeviceNoteData::from($entry['note']);
    $new = $note->exchange;

    expect($note->note->number)->toBe('P1/R2627/0001')
        ->and($note->note->exchangeType)->toBe('sales_invoice')
        ->and($note->invoiceId)->toBe(strtolower((string) $entry['returned']['id']))
        ->and($note->gstReduced)->toBeTrue()
        ->and($note->totalPaise)->toBe(11_800)
        ->and($note->exchangePaise())->toBe(11_800)
        ->and(DeviceNoteFigureCheck::problems($note, false))->toBe([])
        ->and($new)->not->toBeNull();

    assert($new instanceof DeviceBillData);
    $fromNote = array_values(array_filter($new->payments, fn (Payment $payment): bool => $payment->mode === SalesInvoicePayment::EXCHANGE));

    expect($new->bill->number)->toBe('P1/2627/00002')
        ->and($new->bill->date->toDateString())->toBe($note->note->date->toDateString())
        ->and($new->totalPaise)->toBe(23_600)
        ->and($new->cashPaise())->toBe(11_800)
        ->and(DeviceBillFigureCheck::problems($new))->toBe([])
        ->and($fromNote)->toHaveCount(1)
        ->and($fromNote[0]->amountPaise)->toBe($note->exchangePaise())
        ->and($fromNote[0]->creditNoteId)->toBe($note->note->id);
});
