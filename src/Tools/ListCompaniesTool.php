<?php

namespace Platform\Crm\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Tools\Concerns\HasStandardGetOperations;
use Platform\Crm\Models\CrmCompany;
use Platform\Crm\Tools\Concerns\ResolvesCrmTeam;
use Illuminate\Support\Facades\Gate;

/**
 * Tool zum Auflisten von Companies im CRM-Modul
 */
class ListCompaniesTool implements ToolContract, ToolMetadataContract
{
    use HasStandardGetOperations;
    use ResolvesCrmTeam;

    public function getName(): string
    {
        return 'crm.companies.GET';
    }

    public function getDescription(): string
    {
        return 'GET /companies?team_id={id}&filters=[...]&search=...&sort=[...] - Listet Companies auf. REST-Parameter: team_id (optional, integer) - Filter nach Team-ID. Wenn nicht angegeben, wird automatisch das aktuelle Team aus dem Kontext verwendet. filters (optional, array) - Filter-Array mit field, op, value. search (optional, string) - Suchbegriff. sort (optional, array) - Sortierung mit field, dir. limit/offset (optional) - Pagination.';
    }

    public function getSchema(): array
    {
        return $this->mergeSchemas(
            $this->getStandardGetSchema(),
            [
                'properties' => [
                    'team_id' => [
                        'type' => 'integer',
                        'description' => 'REST-Parameter (optional): Filter nach Team-ID. Wenn nicht angegeben, wird automatisch das aktuelle Team aus dem Kontext verwendet.'
                    ],
                    'is_active' => [
                        'type' => 'boolean',
                        'description' => 'Optional: Filter nach aktiv/inaktiv Status.'
                    ],
                    'name_search' => [
                        'type' => 'string',
                        'description' => 'Optional: Suche nach Company-Namen (Legacy - nutze stattdessen search Parameter).'
                    ]
                ]
            ]
        );
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (!$context->user) {
                return ToolResult::error('AUTH_ERROR', 'Kein User im Kontext gefunden.');
            }

            // Team-Filter bestimmen
            // WICHTIG: Behandle 0 als "nicht gesetzt" (OpenAI sendet manchmal 0 statt null)
            $teamIdArg = $arguments['team_id'] ?? null;
            if ($teamIdArg === 0 || $teamIdArg === '0') {
                $teamIdArg = null;
            }
            
            // CRM ist root-scoped: egal ob Root- oder Child-Team übergeben wird → immer Root-Team nutzen
            $teamIdArg = $this->normalizeToRootTeamId(
                is_numeric($teamIdArg) ? (int)$teamIdArg : null,
                $context->user
            ) ?? $context->team?->id;
            
            if (!$teamIdArg) {
                return ToolResult::error('MISSING_TEAM', 'Kein Team angegeben und kein Team im Kontext gefunden. Nutze "core.teams.GET" um verfügbare Teams zu sehen, oder gib team_id explizit an.');
            }
            
            // Zugriff: Für CRM reicht es, wenn der User im Root-Team ODER in einem Kind-Team ist.
            $userHasAccess = $this->userHasAccessToCrmRootTeam($context->user, (int)$teamIdArg);
            if (!$userHasAccess) {
                return ToolResult::error('ACCESS_DENIED', "Du hast keinen Zugriff auf Team-ID {$teamIdArg}. Nutze 'core.teams.GET' um verfügbare Teams zu sehen.");
            }
            
            // Query aufbauen - nur Companies dieses Teams (CRM-UI arbeitet root-scoped)
            $query = CrmCompany::query()
                ->where('team_id', $teamIdArg)
                ->with(['industry', 'legalForm', 'contactStatus', 'companyType', 'country', 'createdByUser', 'ownedByUser']);

            // Standard-Operationen anwenden
            $this->applyStandardFilters($query, $arguments, [
                'name', 'legal_name', 'trading_name', 'website', 'description', 'is_active',
                'industry_id', 'legal_form_id', 'contact_status_id', 'company_type_id', 'country_id',
                'created_at', 'updated_at'
            ]);

            // Legacy: name_search
            if (!empty($arguments['name_search'])) {
                $query->where(function ($q) use ($arguments) {
                    $q->where('name', 'like', '%' . $arguments['name_search'] . '%')
                      ->orWhere('legal_name', 'like', '%' . $arguments['name_search'] . '%')
                      ->orWhere('trading_name', 'like', '%' . $arguments['name_search'] . '%');
                });
            }

            // is_active Filter
            if (isset($arguments['is_active'])) {
                $query->where('is_active', $arguments['is_active']);
            }

            // Standard-Sortierung und Pagination
            $this->applyStandardSorting($query, $arguments, 'name', 'asc');
            $result = $this->applyStandardPaginationResult($query, $arguments);

            // Formatierung (Safety: nie Companies zurückgeben, die Policy-seitig nicht sichtbar sind)
            $companies = $result['data']->filter(fn($c) => Gate::forUser($context->user)->allows('view', $c))
                ->values()
                ->map(function ($company) {
                return [
                    'id' => $company->id,
                    'uuid' => $company->uuid,
                    'name' => $company->name,
                    'legal_name' => $company->legal_name,
                    'trading_name' => $company->trading_name,
                    'website' => $company->website,
                    'description' => $company->description,
                    'industry' => $company->industry?->name,
                    'legal_form' => $company->legalForm?->name,
                    'contact_status' => $company->contactStatus?->name,
                    'company_type' => $company->companyType?->name,
                    'country' => $company->country?->name,
                    'is_active' => $company->is_active,
                    'created_by' => $company->createdByUser?->name,
                    'owned_by' => $company->ownedByUser?->name,
                    'created_at' => $company->created_at->toIso8601String(),
                    'updated_at' => $company->updated_at->toIso8601String(),
                ];
            })->toArray();

            return ToolResult::success([
                'companies' => $companies,
                'pagination' => $result['pagination'],
                'team_id' => $teamIdArg,
                'message' => count($companies) . ' Company(s) gefunden (Team-ID: ' . $teamIdArg . ').'
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Auflisten der Companies: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'read_only' => true,
            'category' => 'read',
            'tags' => ['crm', 'company', 'list'],
            'risk_level' => 'read',
            'output_schema' => [
                'type' => 'object',
                'description' => 'Liste von CRM-Companies (policy-gefiltert) mit Pagination und Team-Bezug.',
                'properties' => [
                    'companies' => ['type' => 'array', 'description' => 'Gefundene Companies (nur sichtbare).', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'uuid' => ['type' => 'string'],
                        'name' => ['type' => ['string', 'null']],
                        'legal_name' => ['type' => ['string', 'null']],
                        'trading_name' => ['type' => ['string', 'null']],
                        'website' => ['type' => ['string', 'null']],
                        'description' => ['type' => ['string', 'null']],
                        'industry' => ['type' => ['string', 'null'], 'description' => 'Branchen-Name (aufgelöst).'],
                        'legal_form' => ['type' => ['string', 'null']],
                        'contact_status' => ['type' => ['string', 'null']],
                        'company_type' => ['type' => ['string', 'null']],
                        'country' => ['type' => ['string', 'null']],
                        'is_active' => ['type' => 'boolean'],
                        'created_by' => ['type' => ['string', 'null'], 'description' => 'Name des Erstellers.'],
                        'owned_by' => ['type' => ['string', 'null'], 'description' => 'Name des Besitzers.'],
                        'created_at' => ['type' => 'string', 'description' => 'ISO-8601.'],
                        'updated_at' => ['type' => 'string', 'description' => 'ISO-8601.'],
                    ]]],
                    'pagination' => ['type' => 'object', 'description' => 'Pagination-Infos.', 'properties' => [
                        'limit' => ['type' => 'integer'],
                        'offset' => ['type' => 'integer'],
                        'total' => ['type' => 'integer', 'description' => 'Gesamtzahl vor limit/offset (vor Policy-Filter).'],
                        'returned' => ['type' => 'integer', 'description' => 'Anzahl vor Policy-Filter.'],
                        'has_more' => ['type' => 'boolean', 'description' => 'Weitere Einträge verfügbar?'],
                    ]],
                    'team_id' => ['type' => 'integer', 'description' => 'Verwendetes (Root-)Team.'],
                    'message' => ['type' => 'string', 'description' => 'Menschenlesbare Zusammenfassung.'],
                ],
            ],
        ];
    }
}

