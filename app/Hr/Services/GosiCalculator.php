<?php

namespace App\Hr\Services;

use App\Hr\Enums\IdDocumentType;
use App\Hr\Models\EmployeeProfile;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Saudi social-insurance contributions on basic wage plus housing.
 * Rates follow the scheme in force on the pay date. Amounts are halalas.
 */
final class GosiCalculator
{
    public const WAGE_CAP_CENTS = 4_500_000;

    public const SAUDI_MINIMUM_CENTS = 150_000;

    /**
     * @return array{contributory_cents: int, employee_cents: int, employer_cents: int, scheme: string}
     */
    public function forEmployee(EmployeeProfile $profile, int $basicCents, int $housingCents, CarbonInterface $payDate): array
    {
        $type = $profile->id_document_type;

        if (! $type instanceof IdDocumentType) {
            throw ValidationException::withMessages([
                'id_document_type' => __('Set the employee ID type before calculating GOSI.'),
            ]);
        }

        $contributory = min(self::WAGE_CAP_CENTS, max(0, $basicCents + $housingCents));

        if ($type === IdDocumentType::NationalId && $contributory > 0) {
            $contributory = max(self::SAUDI_MINIMUM_CENTS, $contributory);
            $contributory = min(self::WAGE_CAP_CENTS, $contributory);
        }

        if ($type === IdDocumentType::Iqama) {
            return [
                'contributory_cents' => $contributory,
                'employee_cents' => 0,
                'employer_cents' => $this->portion($contributory, 200),
                'scheme' => 'occupational_hazards',
            ];
        }

        $annuityBp = $this->annuityBasisPoints($profile, $payDate);
        $employee = $this->portion($contributory, $annuityBp) + $this->portion($contributory, 75);
        $employer = $this->portion($contributory, $annuityBp) + $this->portion($contributory, 200) + $this->portion($contributory, 75);

        return [
            'contributory_cents' => $contributory,
            'employee_cents' => $employee,
            'employer_cents' => $employer,
            'scheme' => $this->usesNewLaw($profile) ? 'new_law' : 'legacy',
        ];
    }

    private function usesNewLaw(EmployeeProfile $profile): bool
    {
        return $profile->hired_on !== null && $profile->hired_on->toDateString() >= '2024-07-03';
    }

    private function annuityBasisPoints(EmployeeProfile $profile, CarbonInterface $payDate): int
    {
        if (! $this->usesNewLaw($profile)) {
            return 900;
        }

        $date = $payDate->toDateString();

        return match (true) {
            $date >= '2028-07-01' => 1100,
            $date >= '2027-07-01' => 1050,
            $date >= '2026-07-01' => 1000,
            $date >= '2025-07-01' => 950,
            default => 900,
        };
    }

    private function portion(int $wageCents, int $basisPoints): int
    {
        return (int) round($wageCents * $basisPoints / 10000);
    }
}
