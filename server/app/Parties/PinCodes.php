<?php

declare(strict_types=1);

namespace App\Parties;

/**
 * Which GST states a PIN code's first two digits belong to (India Post's
 * postal circles), to warn when a party's PIN code and state disagree
 * (ADR 0029 §6). Only a warning: circles cross state borders in places,
 * so each prefix lists every state it is known to serve. A prefix not
 * listed (90–99 is the Army Postal Service) is not checked.
 */
final class PinCodes
{
    private const BY_PREFIX = [
        '11' => ['07'],
        '12' => ['06'], '13' => ['06'],
        '14' => ['03'], '15' => ['03'], '16' => ['03', '04'],
        '17' => ['02'],
        '18' => ['01'], '19' => ['01', '38'],
        '20' => ['09'], '21' => ['09'], '22' => ['09'], '23' => ['09'], '24' => ['09', '05'],
        '25' => ['09'], '26' => ['09', '05'], '27' => ['09'], '28' => ['09'],
        '30' => ['08'], '31' => ['08'], '32' => ['08'], '33' => ['08'], '34' => ['08'],
        '36' => ['24', '26'], '37' => ['24'], '38' => ['24'], '39' => ['24', '26'],
        '40' => ['27', '30'], '41' => ['27'], '42' => ['27'], '43' => ['27'], '44' => ['27'],
        '45' => ['23'], '46' => ['23'], '47' => ['23'], '48' => ['23'], '49' => ['22'],
        '50' => ['36'], '51' => ['37'], '52' => ['37'], '53' => ['37', '34'],
        '56' => ['29'], '57' => ['29'], '58' => ['29'], '59' => ['29'],
        '60' => ['33', '34'], '61' => ['33'], '62' => ['33'], '63' => ['33'], '64' => ['33'],
        '67' => ['32', '34'], '68' => ['32', '31'], '69' => ['32'],
        '70' => ['19'], '71' => ['19'], '72' => ['19'], '73' => ['19', '11'], '74' => ['19', '35'],
        '75' => ['21'], '76' => ['21'], '77' => ['21'],
        '78' => ['18'],
        '79' => ['12', '13', '14', '15', '16', '17', '18'],
        '80' => ['10', '20'], '81' => ['10', '20'], '82' => ['10', '20'], '83' => ['10', '20'],
        '84' => ['10', '20'], '85' => ['10', '20'],
    ];

    /** A 6-digit PIN code that doesn't start with 0. */
    public static function isValid(string $pin): bool
    {
        return preg_match('/^[1-9][0-9]{5}$/', $pin) === 1;
    }

    /**
     * Whether $pin may be in $stateCode; true when its prefix isn't known.
     */
    public static function matches(string $pin, string $stateCode): bool
    {
        $states = self::BY_PREFIX[substr($pin, 0, 2)] ?? null;

        return $states === null || in_array($stateCode, $states, true);
    }
}
