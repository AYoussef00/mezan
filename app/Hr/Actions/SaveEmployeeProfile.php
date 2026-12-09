<?php

namespace App\Hr\Actions;

use App\Hr\Enums\EmploymentStatus;
use App\Hr\Enums\IdDocumentType;
use App\Hr\Models\Department;
use App\Hr\Models\EmployeeProfile;
use App\Hr\Models\Position;
use App\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveEmployeeProfile
{
    /**
     * @param  array{
     *   contact_id: int,
     *   department_id?: ?int,
     *   position_id?: ?int,
     *   manager_contact_id?: ?int,
     *   employee_number?: ?string,
     *   employment_status?: string,
     *   work_location?: ?string,
     *   hired_on?: ?string,
     *   terminated_on?: ?string,
     *   notes?: ?string,
     *   work_email?: ?string,
     *   personal_email?: ?string,
     *   mobile_phone?: ?string,
     *   work_phone?: ?string,
     *   emergency_contact_name?: ?string,
     *   emergency_contact_phone?: ?string,
     *   national_id?: ?string,
     *   id_document_type?: ?string,
     *   id_expires_on?: ?string,
     *   passport_number?: ?string,
     *   passport_expires_on?: ?string,
     *   iban?: ?string,
     *   bank_name?: ?string,
     *   date_of_birth?: ?string
     * }  $data
     */
    public function handle(array $data, ?EmployeeProfile $profile = null): EmployeeProfile
    {
        return DB::transaction(function () use ($data, $profile): EmployeeProfile {
            $contact = Contact::query()
                ->where('is_employee', true)
                ->whereKey($data['contact_id'])
                ->first();

            if ($contact === null) {
                throw ValidationException::withMessages([
                    'contact_id' => __('Select an employee contact.'),
                ]);
            }

            foreach (['department_id' => Department::class, 'position_id' => Position::class] as $key => $model) {
                $id = $data[$key] ?? null;
                if ($id !== null && ! $model::whereKey($id)->exists()) {
                    throw ValidationException::withMessages([
                        $key => __('The selected value is invalid.'),
                    ]);
                }
            }

            $managerId = $data['manager_contact_id'] ?? null;
            if ($managerId !== null) {
                if ((int) $managerId === (int) $contact->id
                    || ! Contact::where('is_employee', true)->whereKey($managerId)->exists()) {
                    throw ValidationException::withMessages([
                        'manager_contact_id' => __('Select a valid manager.'),
                    ]);
                }
            }

            $status = EmploymentStatus::tryFrom((string) ($data['employment_status'] ?? EmploymentStatus::Active->value))
                ?? EmploymentStatus::Active;

            $idType = null;
            if (filled($data['id_document_type'] ?? null)) {
                $idType = IdDocumentType::tryFrom((string) $data['id_document_type']);
                if ($idType === null) {
                    throw ValidationException::withMessages([
                        'id_document_type' => __('The selected value is invalid.'),
                    ]);
                }
            }

            $nullable = static fn (?string $value): ?string => filled($value) ? trim((string) $value) : null;

            $iban = $nullable($data['iban'] ?? null);
            if ($iban !== null) {
                $iban = strtoupper(str_replace(' ', '', $iban));
            }

            $profile ??= EmployeeProfile::query()->firstOrNew(['contact_id' => $contact->id]);
            $profile->fill([
                'contact_id' => $contact->id,
                'department_id' => $data['department_id'] ?? null,
                'position_id' => $data['position_id'] ?? null,
                'manager_contact_id' => $managerId,
                'employee_number' => $nullable($data['employee_number'] ?? null),
                'employment_status' => $status,
                'work_location' => $nullable($data['work_location'] ?? null),
                'hired_on' => $data['hired_on'] ?? null,
                'terminated_on' => $data['terminated_on'] ?? null,
                'notes' => $data['notes'] ?? null,
                'work_email' => $nullable($data['work_email'] ?? null),
                'personal_email' => $nullable($data['personal_email'] ?? null),
                'mobile_phone' => $nullable($data['mobile_phone'] ?? null),
                'work_phone' => $nullable($data['work_phone'] ?? null),
                'emergency_contact_name' => $nullable($data['emergency_contact_name'] ?? null),
                'emergency_contact_phone' => $nullable($data['emergency_contact_phone'] ?? null),
                'national_id' => $nullable($data['national_id'] ?? null),
                'id_document_type' => $idType,
                'id_expires_on' => $data['id_expires_on'] ?? null,
                'passport_number' => $nullable($data['passport_number'] ?? null),
                'passport_expires_on' => $data['passport_expires_on'] ?? null,
                'iban' => $iban,
                'bank_name' => $nullable($data['bank_name'] ?? null),
                'date_of_birth' => $data['date_of_birth'] ?? null,
            ]);
            $profile->save();

            // Keep the contact phone/email in sync when HR provides them and contact is empty.
            $contactUpdates = [];
            if (blank($contact->email) && filled($profile->work_email)) {
                $contactUpdates['email'] = $profile->work_email;
            }
            if (blank($contact->phone) && filled($profile->mobile_phone)) {
                $contactUpdates['phone'] = $profile->mobile_phone;
            }
            if (blank($contact->mobile) && filled($profile->mobile_phone)) {
                $contactUpdates['mobile'] = $profile->mobile_phone;
            }
            if ($contactUpdates !== []) {
                $contact->forceFill($contactUpdates)->save();
            }

            return $profile->fresh(['contact', 'department', 'position']);
        });
    }
}
