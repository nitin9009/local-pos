<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Devices\KeyEscrows;
use App\Devices\NoEscrowKey;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Support\FieldErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A counter's database key, wrapped on the device to the escrow public key
 * it carries compiled in (ADR 0047 §7). The server stores the blob and
 * can't open it. The blob is never logged or sent back.
 */
final class KeyEscrowController extends Controller
{
    public function store(Request $request, KeyEscrows $escrows): JsonResponse
    {
        $input = $request->validate([
            'escrow_key_id' => ['required', 'string', 'max:10'],
            'db_key_id' => ['required', 'uuid'],
            'label' => ['required', 'string', 'max:120'],
            // 512 bytes in base64 is 684 characters.
            'blob' => ['required', 'string', 'size:684'],
        ]);
        $device = AuthenticateDevice::device($request);

        try {
            $result = $escrows->store(
                $device,
                (string) $input['escrow_key_id'],
                (string) $input['db_key_id'],
                (string) $input['label'],
                (string) $input['blob'],
            );
        } catch (NoEscrowKey $none) {
            return response()->json(['message' => $none->getMessage(), 'status' => 'no_escrow_key'], 409);
        } catch (FieldErrors $refused) {
            throw ValidationException::withMessages($refused->errors);
        }

        $escrow = $result['escrow'];

        return response()->json([
            'status' => $result['stored'] ? 'stored' : 'already_held',
            'escrow_key_id' => $escrow->escrow_key_id,
            'db_key_id' => $escrow->db_key_id,
            'blob_sha256' => $escrow->blob_sha256,
        ], $result['stored'] ? 201 : 200);
    }
}
