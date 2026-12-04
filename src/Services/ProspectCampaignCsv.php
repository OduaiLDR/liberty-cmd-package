<?php

declare(strict_types=1);

namespace Cmd\Reports\Services;

final class ProspectCampaignCsv
{
    public const COLUMNS = [
        'campaign_id' => 'number',
        'first_name' => 'text',
        'last_name' => 'text',
        'country_code' => 'text',
        'state_code' => 'text',
        'mobile_number' => 'text',
        'external_system_id' => 'text',
        'source' => 'text',
        'personal_loan_amount' => 'number',
    ];

    public const PROSPECT_COLUMNS = ['first_name', 'last_name', 'state', 'phone', 'personal_loan_amount'];

    public static function rules(): array
    {
        return [
            'campaign' => ['sometimes', 'required', 'array:source,personal_loan_amount'],
            'campaign.source' => ['required_with:campaign', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_. -]*\z/'],
            'campaign.personal_loan_amount' => ['sometimes', 'nullable', 'string', 'regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/'],
        ];
    }

    public static function catalog(): array
    {
        $fields = [];
        foreach (self::COLUMNS as $id => $type) {
            $fields[] = ['id' => $id, 'label' => $id, 'type' => $type];
        }

        return $fields;
    }

    /** @return list<string>|null */
    public static function cells(object $prospect, array $campaign, ?string $existingMailerId = null): ?array
    {
        $phone = ProspectListFields::usPhoneDigits($prospect->phone);
        if ($phone === null) {
            return null;
        }

        $state = strtoupper(trim((string) $prospect->state));
        // Without one amount for the whole file, each person's TU debt rounded up to the next $1,000, as the column export.
        $loanAmount = trim((string) ($campaign['personal_loan_amount'] ?? ''));
        if ($loanAmount === '') {
            $loanAmount = (string) (ProspectListFields::csvCell($prospect, 'personal_loan_amount', 'number') ?? '');
        }

        return [
            '', // The file writer fills the campaign ID after choosing the file part.
            (string) ProspectListFields::csvCell($prospect, 'first_name', 'text'),
            (string) ProspectListFields::csvCell($prospect, 'last_name', 'text'),
            'US',
            preg_match('/\A[A-Z]{2}\z/', $state) === 1 ? $state : '',
            sprintf('(%s) %s-%s', substr($phone, 0, 3), substr($phone, 3, 3), substr($phone, 6)),
            $campaign['mailer_id'] ?? ProspectListFields::escapeCsvText(trim($existingMailerId ?? '')),
            $campaign['source'],
            $loanAmount,
        ];
    }
}
