<?php
declare(strict_types=1);

/**
 * Pure payroll maths (all amounts in integer cents) so it can be unit-tested without a database.
 * $rules = [
 *   'nssf_employee_rate'=>0.05, 'nssf_employer_rate'=>0.10, 'paye_deducts_lst'=>bool,
 *   'surcharge_threshold'=>?float (monthly), 'surcharge_rate'=>?float,
 *   'bands'=>[ ['lower_bound'=>0,'rate'=>0,'base_tax'=>0], ... ]
 * ]
 * Mirrors the workbook layout: Gross (A=K+L), LST, PAYE taxable (gross - LST when configured), NSSF, PAYE,
 * total statutory (D = LST + NSSF + PAYE), then Net = Gross - D - savings - advance - loan.
 */
function paye_for(int $taxableCents, array $rules): int
{
    $bands = $rules['bands'];
    usort($bands, fn($a, $b) => (float)$b['lower_bound'] <=> (float)$a['lower_bound']);
    $tax = 0;
    foreach ($bands as $b) {
        $lower = to_cents($b['lower_bound']);
        if ($taxableCents > $lower) {
            $tax = to_cents($b['base_tax']) + (int) round((float)$b['rate'] * ($taxableCents - $lower));
            break;
        }
    }
    if (!empty($rules['surcharge_threshold']) && !empty($rules['surcharge_rate'])) {
        $th = to_cents($rules['surcharge_threshold']);
        if ($taxableCents > $th) $tax += (int) round((float)$rules['surcharge_rate'] * ($taxableCents - $th));
    }
    return $tax;
}

function payroll_compute(array $in, array $rules): array
{
    $basic = to_cents($in['basic'] ?? 0);
    $allow = to_cents($in['allowances'] ?? 0);
    $ot    = to_cents($in['overtime'] ?? 0);
    $lst   = to_cents($in['lst'] ?? 0);
    $sav   = to_cents($in['savings'] ?? 0);
    $adv   = to_cents($in['advance'] ?? 0);
    $loan  = to_cents($in['loan'] ?? 0);
    foreach ([$basic, $allow, $ot, $lst, $sav, $adv, $loan] as $v) if ($v < 0) throw new UserError('Payroll amounts cannot be negative.');

    $gross = $basic + $allow + $ot;
    $base  = max(0, $gross - (!empty($rules['paye_deducts_lst']) ? $lst : 0));
    $nssfEe = (int) round((float)$rules['nssf_employee_rate'] * $gross);
    $nssfEr = (int) round((float)$rules['nssf_employer_rate'] * $gross);
    $paye  = paye_for($base, $rules);
    $stat  = $lst + $nssfEe + $paye;
    $net   = $gross - $stat - $sav - $adv - $loan;
    return [
        'basic' => $basic, 'allowances' => $allow, 'overtime' => $ot, 'gross' => $gross, 'lst' => $lst,
        'paye_base' => $base, 'nssf_employee' => $nssfEe, 'nssf_employer' => $nssfEr, 'paye' => $paye,
        'total_statutory' => $stat, 'savings' => $sav, 'advance' => $adv, 'loan' => $loan, 'net_pay' => $net,
    ];
}

/** Verified rule set covering the whole period, or throw. */
function payroll_rules(int $year, int $month): array
{
    $first = sprintf('%04d-%02d-01', $year, $month);
    $last  = date('Y-m-t', strtotime($first));
    $rs = row('SELECT * FROM tax_rule_sets WHERE is_verified AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
               ORDER BY effective_from DESC LIMIT 1', [$first, $last]);
    if (!$rs) throw new UserError('No VERIFIED tax rule set covers ' . date('F Y', strtotime($first)) . '. An administrator must review and verify the rates in Settings > Tax rules first.');
    $rs['bands'] = rows('SELECT lower_bound, rate, base_tax FROM paye_bands WHERE rule_set_id = ? ORDER BY lower_bound', [$rs['id']]);
    if (!$rs['bands']) throw new UserError('The tax rule set has no PAYE bands.');
    return $rs;
}
