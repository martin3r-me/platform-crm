<?php

namespace Platform\Crm\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Crm\Models\CrmCompany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Auth\Access\AuthorizationException;

class GetCompanyTool implements ToolContract, ToolMetadataContract
{
    public function getName(): string
    {
        return 'crm.company.GET';
    }

    public function getDescription(): string
    {
        return 'GET /companies/{id} - Ruft eine einzelne CRM-Company inkl. E-Mails/Telefon/Adressen/Contact-Relations ab. REST-Parameter: company_id (required, integer).';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'company_id' => [
                    'type' => 'integer',
                    'description' => 'ID der Company (ERFORDERLICH). Nutze "crm.companies.GET" um Companies zu finden.',
                ],
            ],
            'required' => ['company_id'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (!$context->user) {
                return ToolResult::error('AUTH_ERROR', 'Kein User im Kontext gefunden.');
            }

            $id = $arguments['company_id'] ?? null;
            if (!$id) {
                return ToolResult::error('VALIDATION_ERROR', 'company_id ist erforderlich.');
            }

            $company = CrmCompany::with([
                'industry',
                'legalForm',
                'contactStatus',
                'companyType',
                'country',
                'createdByUser',
                'ownedByUser',
                'phoneNumbers.phoneType',
                'emailAddresses.emailType',
                'postalAddresses.country',
                'postalAddresses.state',
                'postalAddresses.addressType',
                'contactRelations.contact',
            ])->find($id);

            if (!$company) {
                return ToolResult::error('COMPANY_NOT_FOUND', 'Die angegebene Company wurde nicht gefunden.');
            }

            try {
                Gate::forUser($context->user)->authorize('view', $company);
            } catch (AuthorizationException $e) {
                return ToolResult::error('ACCESS_DENIED', 'Du hast keinen Zugriff auf diese Company (Policy).');
            }

            $emails = $company->emailAddresses->map(function ($e) {
                return [
                    'id' => $e->id,
                    'uuid' => $e->uuid,
                    'email_address' => $e->email_address,
                    'email_type' => $e->emailType?->name,
                    'email_type_id' => $e->email_type_id,
                    'is_primary' => (bool)$e->is_primary,
                    'is_active' => (bool)$e->is_active,
                    'is_verified' => (bool)$e->is_verified,
                ];
            })->values()->toArray();

            $phones = $company->phoneNumbers->map(function ($p) {
                return [
                    'id' => $p->id,
                    'uuid' => $p->uuid,
                    'raw_input' => $p->raw_input,
                    'international' => $p->international,
                    'national' => $p->national,
                    'country_code' => $p->country_code,
                    'phone_type' => $p->phoneType?->name,
                    'phone_type_id' => $p->phone_type_id,
                    'is_primary' => (bool)$p->is_primary,
                    'is_active' => (bool)$p->is_active,
                ];
            })->values()->toArray();

            $addresses = $company->postalAddresses->map(function ($a) {
                return [
                    'id' => $a->id,
                    'uuid' => $a->uuid,
                    'street' => $a->street,
                    'house_number' => $a->house_number,
                    'postal_code' => $a->postal_code,
                    'city' => $a->city,
                    'additional_info' => $a->additional_info,
                    'country' => $a->country?->name,
                    'country_id' => $a->country_id,
                    'state' => $a->state?->name,
                    'state_id' => $a->state_id,
                    'address_type' => $a->addressType?->name,
                    'address_type_id' => $a->address_type_id,
                    'is_primary' => (bool)$a->is_primary,
                    'is_active' => (bool)$a->is_active,
                ];
            })->values()->toArray();

            $contacts = $company->contactRelations->map(function ($rel) {
                return [
                    'relation_id' => $rel->id,
                    'contact_id' => $rel->contact_id,
                    'contact_name' => $rel->contact?->name,
                    'relation_type_id' => $rel->relation_type_id,
                    'position' => $rel->position,
                    'is_primary' => (bool)$rel->is_primary,
                    'start_date' => $rel->start_date?->toDateString(),
                    'end_date' => $rel->end_date?->toDateString(),
                ];
            })->values()->toArray();

            return ToolResult::success([
                'id' => $company->id,
                'uuid' => $company->uuid,
                'team_id' => $company->team_id,
                'name' => $company->name,
                'legal_name' => $company->legal_name,
                'trading_name' => $company->trading_name,
                'registration_number' => $company->registration_number,
                'register_court' => $company->register_court,
                'tax_number' => $company->tax_number,
                'vat_number' => $company->vat_number,
                'website' => $company->website,
                'description' => $company->description,
                'notes' => $company->notes,
                'industry' => $company->industry?->name,
                'industry_id' => $company->industry_id,
                'legal_form' => $company->legalForm?->name,
                'legal_form_id' => $company->legal_form_id,
                'contact_status' => $company->contactStatus?->name,
                'contact_status_id' => $company->contact_status_id,
                'company_type' => $company->companyType?->name,
                'company_type_id' => $company->company_type_id,
                'country' => $company->country?->name,
                'country_id' => $company->country_id,
                'is_active' => (bool)$company->is_active,
                'created_by_user_id' => $company->created_by_user_id,
                'owned_by_user_id' => $company->owned_by_user_id,
                'emails' => $emails,
                'phones' => $phones,
                'postal_addresses' => $addresses,
                'contacts' => $contacts,
                'created_at' => $company->created_at?->toIso8601String(),
                'updated_at' => $company->updated_at?->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der Company: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'read',
            'tags' => ['crm', 'company', 'get'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'description' => 'Einzelne CRM-Company inkl. E-Mails, Telefonnummern, Postadressen und Contact-Relations.',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => 'Company-ID.'],
                    'uuid' => ['type' => 'string'],
                    'team_id' => ['type' => ['integer', 'null']],
                    'name' => ['type' => ['string', 'null']],
                    'legal_name' => ['type' => ['string', 'null']],
                    'trading_name' => ['type' => ['string', 'null']],
                    'registration_number' => ['type' => ['string', 'null']],
                    'register_court' => ['type' => ['string', 'null']],
                    'tax_number' => ['type' => ['string', 'null']],
                    'vat_number' => ['type' => ['string', 'null']],
                    'website' => ['type' => ['string', 'null']],
                    'description' => ['type' => ['string', 'null']],
                    'notes' => ['type' => ['string', 'null']],
                    'industry' => ['type' => ['string', 'null'], 'description' => 'Branchen-Name (aufgelöst).'],
                    'industry_id' => ['type' => ['integer', 'null']],
                    'legal_form' => ['type' => ['string', 'null']],
                    'legal_form_id' => ['type' => ['integer', 'null']],
                    'contact_status' => ['type' => ['string', 'null']],
                    'contact_status_id' => ['type' => ['integer', 'null']],
                    'company_type' => ['type' => ['string', 'null']],
                    'company_type_id' => ['type' => ['integer', 'null']],
                    'country' => ['type' => ['string', 'null']],
                    'country_id' => ['type' => ['integer', 'null']],
                    'is_active' => ['type' => 'boolean'],
                    'created_by_user_id' => ['type' => ['integer', 'null']],
                    'owned_by_user_id' => ['type' => ['integer', 'null']],
                    'emails' => ['type' => 'array', 'description' => 'E-Mail-Adressen.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'email_address' => ['type' => ['string', 'null']],
                        'email_type' => ['type' => ['string', 'null']],
                        'email_type_id' => ['type' => ['integer', 'null']],
                        'is_primary' => ['type' => 'boolean'],
                        'is_active' => ['type' => 'boolean'],
                        'is_verified' => ['type' => 'boolean'],
                    ]]],
                    'phones' => ['type' => 'array', 'description' => 'Telefonnummern.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'raw_input' => ['type' => ['string', 'null']],
                        'international' => ['type' => ['string', 'null']],
                        'national' => ['type' => ['string', 'null']],
                        'country_code' => ['type' => ['string', 'null']],
                        'phone_type' => ['type' => ['string', 'null']],
                        'phone_type_id' => ['type' => ['integer', 'null']],
                        'is_primary' => ['type' => 'boolean'],
                        'is_active' => ['type' => 'boolean'],
                    ]]],
                    'postal_addresses' => ['type' => 'array', 'description' => 'Postadressen.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'street' => ['type' => ['string', 'null']],
                        'house_number' => ['type' => ['string', 'null']],
                        'postal_code' => ['type' => ['string', 'null']],
                        'city' => ['type' => ['string', 'null']],
                        'additional_info' => ['type' => ['string', 'null']],
                        'country' => ['type' => ['string', 'null']],
                        'country_id' => ['type' => ['integer', 'null']],
                        'state' => ['type' => ['string', 'null']],
                        'state_id' => ['type' => ['integer', 'null']],
                        'address_type' => ['type' => ['string', 'null']],
                        'address_type_id' => ['type' => ['integer', 'null']],
                        'is_primary' => ['type' => 'boolean'],
                        'is_active' => ['type' => 'boolean'],
                    ]]],
                    'contacts' => ['type' => 'array', 'description' => 'Verknüpfte Contacts (Contact-Relations).', 'items' => ['type' => 'object', 'properties' => [
                        'relation_id' => ['type' => 'integer'],
                        'contact_id' => ['type' => ['integer', 'null']],
                        'contact_name' => ['type' => ['string', 'null']],
                        'relation_type_id' => ['type' => ['integer', 'null']],
                        'position' => ['type' => ['string', 'null']],
                        'is_primary' => ['type' => 'boolean'],
                        'start_date' => ['type' => ['string', 'null'], 'description' => 'Datum (Y-m-d).'],
                        'end_date' => ['type' => ['string', 'null'], 'description' => 'Datum (Y-m-d).'],
                    ]]],
                    'created_at' => ['type' => ['string', 'null'], 'description' => 'ISO-8601.'],
                    'updated_at' => ['type' => ['string', 'null'], 'description' => 'ISO-8601.'],
                ],
            ],
        ];
    }
}


