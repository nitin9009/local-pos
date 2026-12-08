<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TableGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two platform masters, changed only by migration (ADR 0026 §1, §2).
 *
 * - gst_states: the codes that begin a GSTIN, replacing config/gst.php.
 *   25 and 28 are legacy (existing companies keep them; new or changed
 *   companies can't choose them). 96 Foreign Country is a place of supply
 *   only. companies.state_code now references it: added NOT VALID, then
 *   validated, so existing rows are checked once.
 * - uqc_codes: the GST portal's Unit Quantity Codes, for tenant units.
 *
 * The runtime user may only read both, and their rows are never deleted.
 */
return new class extends Migration
{
    /** code => [name, intra-state levy, legacy, place of supply only] */
    private const STATES = [
        '01' => ['Jammu and Kashmir', 'SGST', false, false],
        '02' => ['Himachal Pradesh', 'SGST', false, false],
        '03' => ['Punjab', 'SGST', false, false],
        '04' => ['Chandigarh', 'UTGST', false, false],
        '05' => ['Uttarakhand', 'SGST', false, false],
        '06' => ['Haryana', 'SGST', false, false],
        '07' => ['Delhi', 'SGST', false, false],
        '08' => ['Rajasthan', 'SGST', false, false],
        '09' => ['Uttar Pradesh', 'SGST', false, false],
        '10' => ['Bihar', 'SGST', false, false],
        '11' => ['Sikkim', 'SGST', false, false],
        '12' => ['Arunachal Pradesh', 'SGST', false, false],
        '13' => ['Nagaland', 'SGST', false, false],
        '14' => ['Manipur', 'SGST', false, false],
        '15' => ['Mizoram', 'SGST', false, false],
        '16' => ['Tripura', 'SGST', false, false],
        '17' => ['Meghalaya', 'SGST', false, false],
        '18' => ['Assam', 'SGST', false, false],
        '19' => ['West Bengal', 'SGST', false, false],
        '20' => ['Jharkhand', 'SGST', false, false],
        '21' => ['Odisha', 'SGST', false, false],
        '22' => ['Chhattisgarh', 'SGST', false, false],
        '23' => ['Madhya Pradesh', 'SGST', false, false],
        '24' => ['Gujarat', 'SGST', false, false],
        '25' => ['Daman and Diu', 'UTGST', true, false],
        '26' => ['Dadra and Nagar Haveli and Daman and Diu', 'UTGST', false, false],
        '27' => ['Maharashtra', 'SGST', false, false],
        '28' => ['Andhra Pradesh (before 2014)', 'SGST', true, false],
        '29' => ['Karnataka', 'SGST', false, false],
        '30' => ['Goa', 'SGST', false, false],
        '31' => ['Lakshadweep', 'UTGST', false, false],
        '32' => ['Kerala', 'SGST', false, false],
        '33' => ['Tamil Nadu', 'SGST', false, false],
        '34' => ['Puducherry', 'SGST', false, false],
        '35' => ['Andaman and Nicobar Islands', 'UTGST', false, false],
        '36' => ['Telangana', 'SGST', false, false],
        '37' => ['Andhra Pradesh', 'SGST', false, false],
        '38' => ['Ladakh', 'UTGST', false, false],
        '96' => ['Foreign Country', null, false, true],
        '97' => ['Other Territory', 'UTGST', false, false],
    ];

    /** The GST portal's Unit Quantity Codes. */
    private const UQC = [
        'BAG' => 'Bags',
        'BAL' => 'Bale',
        'BDL' => 'Bundles',
        'BKL' => 'Buckles',
        'BOU' => 'Billions of units',
        'BOX' => 'Box',
        'BTL' => 'Bottles',
        'BUN' => 'Bunches',
        'CAN' => 'Cans',
        'CBM' => 'Cubic metres',
        'CCM' => 'Cubic centimetres',
        'CMS' => 'Centimetres',
        'CTN' => 'Cartons',
        'DOZ' => 'Dozens',
        'DRM' => 'Drums',
        'GGK' => 'Great gross',
        'GMS' => 'Grams',
        'GRS' => 'Gross',
        'GYD' => 'Gross yards',
        'KGS' => 'Kilograms',
        'KLR' => 'Kilolitres',
        'KME' => 'Kilometres',
        'LTR' => 'Litres',
        'MLT' => 'Millilitres',
        'MTR' => 'Metres',
        'MTS' => 'Metric tonnes',
        'NOS' => 'Numbers',
        'OTH' => 'Others',
        'PAC' => 'Packs',
        'PCS' => 'Pieces',
        'PRS' => 'Pairs',
        'QTL' => 'Quintals',
        'ROL' => 'Rolls',
        'SET' => 'Sets',
        'SQF' => 'Square feet',
        'SQM' => 'Square metres',
        'SQY' => 'Square yards',
        'TBS' => 'Tablets',
        'TGM' => 'Ten gross',
        'THD' => 'Thousands',
        'TON' => 'Tonnes',
        'TUB' => 'Tubes',
        'UGS' => 'US gallons',
        'UNT' => 'Units',
        'YDS' => 'Yards',
    ];

    public function up(): void
    {
        Schema::create('gst_states', function (Blueprint $table): void {
            $table->char('code', 2)->primary();
            $table->string('name', 100);
            $table->string('intra_state_levy', 5)->nullable();
            $table->boolean('legacy')->default(false);
            $table->boolean('place_of_supply_only')->default(false);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.gst_states
                ADD CONSTRAINT gst_states_code_check CHECK (code ~ '^[0-9]{2}$'),
                ADD CONSTRAINT gst_states_levy_check CHECK (intra_state_levy IN ('SGST', 'UTGST')),
                ADD CONSTRAINT gst_states_levy_required_check CHECK (place_of_supply_only OR intra_state_levy IS NOT NULL)
            SQL);
        TableGuards::protect('gst_states');

        $rows = [];
        foreach (self::STATES as $code => [$name, $levy, $legacy, $placeOnly]) {
            $rows[] = ['code' => $code, 'name' => $name, 'intra_state_levy' => $levy, 'legacy' => $legacy, 'place_of_supply_only' => $placeOnly];
        }
        DB::table('gst_states')->insert($rows);

        Schema::create('uqc_codes', function (Blueprint $table): void {
            $table->string('code', 3)->primary();
            $table->string('name', 60);
        });
        DB::statement("ALTER TABLE public.uqc_codes ADD CONSTRAINT uqc_codes_code_check CHECK (code ~ '^[A-Z]{3}$')");
        TableGuards::protect('uqc_codes');

        $rows = [];
        foreach (self::UQC as $code => $name) {
            $rows[] = ['code' => $code, 'name' => $name];
        }
        DB::table('uqc_codes')->insert($rows);

        // Every existing company has a code from config/gst.php, which this
        // table contains, so validation succeeds. Foreign keys are checked
        // without row-level security, so this sees every business's rows.
        DB::statement('ALTER TABLE public.companies ADD CONSTRAINT companies_state_code_foreign FOREIGN KEY (state_code) REFERENCES public.gst_states (code) NOT VALID');
        DB::statement('ALTER TABLE public.companies VALIDATE CONSTRAINT companies_state_code_foreign');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON public.gst_states, public.uqc_codes FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Platform masters are kept; not reversed (expand/contract).');
    }
};
