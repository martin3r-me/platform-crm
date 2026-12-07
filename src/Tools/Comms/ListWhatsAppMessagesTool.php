<?php

namespace Platform\Crm\Tools\Comms;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Crm\Models\CommsChannel;
use Platform\Crm\Models\CommsWhatsAppConversationThread;
use Platform\Crm\Models\CommsWhatsAppMessage;
use Platform\Crm\Models\CommsWhatsAppThread;
use Platform\Core\Tools\Concerns\HasStandardGetOperations;
use Platform\Crm\Tools\Comms\Concerns\ResolvesCommsRootTeam;

class ListWhatsAppMessagesTool implements ToolContract, ToolMetadataContract
{
    use HasStandardGetOperations;
    use ResolvesCommsRootTeam;

    public function getName(): string
    {
        return 'core.comms.whatsapp_messages.GET';
    }

    public function getDescription(): string
    {
        return 'GET /comms/whatsapp_messages – Nachrichten einer WhatsApp-Konversation abrufen. Benötigt thread_id. Optional: conversation_thread_id zum Filtern nach Pseudo-Thread, include_attachments=true für Datei-Anhänge.';
    }

    public function getSchema(): array
    {
        return $this->mergeSchemas(
            $this->getStandardGetSchema(),
            [
                'properties' => [
                    'team_id' => [
                        'type' => 'integer',
                        'description' => 'Optional: Team-ID. Es wird auf das Root-Team aufgelöst.',
                    ],
                    'thread_id' => [
                        'type' => 'integer',
                        'description' => 'ERFORDERLICH: WhatsApp-Thread-ID.',
                    ],
                    'conversation_thread_id' => [
                        'type' => 'integer',
                        'description' => 'Optional: Nur Nachrichten eines bestimmten Konversations-Threads (Pseudo-Thread). Nutze core.comms.whatsapp_threads.GET um aktive/vergangene Konversations-Threads zu sehen.',
                    ],
                    'include_attachments' => [
                        'type' => 'boolean',
                        'description' => 'Optional: Wenn true, werden Datei-Anhänge (ContextFiles) mit zurückgegeben.',
                    ],
                ],
                'required' => ['thread_id'],
            ]
        );
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $resolved = $this->resolveRootTeam($arguments, $context);
            if ($resolved['error']) {
                return $resolved['error'];
            }
            $rootTeam = $resolved['team'];

            $threadId = (int) ($arguments['thread_id'] ?? 0);
            if ($threadId <= 0) {
                return ToolResult::error('VALIDATION_ERROR', 'thread_id ist erforderlich.');
            }

            $includeAttachments = (bool) ($arguments['include_attachments'] ?? false);

            // Find thread and verify access
            $thread = CommsWhatsAppThread::query()
                ->where('team_id', $rootTeam->id)
                ->whereKey($threadId)
                ->first();

            if (!$thread) {
                return ToolResult::error('NOT_FOUND', 'Thread nicht gefunden.');
            }

            // Verify channel access
            $channel = CommsChannel::query()
                ->where('team_id', $rootTeam->id)
                ->whereKey($thread->comms_channel_id)
                ->first();

            if (!$channel) {
                return ToolResult::error('NOT_FOUND', 'Channel zum Thread nicht gefunden.');
            }

            if ($channel->visibility === 'private' && (int) $channel->created_by_user_id !== (int) $context->user->id) {
                if (!$this->isRootTeamAdmin($context, $rootTeam)) {
                    return ToolResult::error('ACCESS_DENIED', 'Du hast keinen Zugriff auf diesen privaten Kanal.');
                }
            }

            // Build query
            $query = CommsWhatsAppMessage::query()
                ->where('comms_whatsapp_thread_id', $threadId)
                ->with('sentByUser:id,name,email');

            // Filter by conversation thread (pseudo-thread)
            $conversationThreadId = isset($arguments['conversation_thread_id']) ? (int) $arguments['conversation_thread_id'] : null;
            if ($conversationThreadId) {
                $query->where('conversation_thread_id', $conversationThreadId);
            }

            $this->applyStandardFilters($query, $arguments, [
                'direction', 'message_type', 'status', 'created_at', 'sent_at',
            ]);
            $this->applyStandardSearch($query, $arguments, ['body']);
            $this->applyStandardSort($query, $arguments, [
                'created_at', 'sent_at',
            ], 'created_at', 'asc');

            $result = $this->applyStandardPaginationResult($query, $arguments);
            $messages = $result['data'];

            $items = $messages->map(function (CommsWhatsAppMessage $m) use ($includeAttachments) {
                $item = [
                    'id' => (int) $m->id,
                    'thread_id' => (int) $m->comms_whatsapp_thread_id,
                    'conversation_thread_id' => $m->conversation_thread_id ? (int) $m->conversation_thread_id : null,
                    'direction' => $m->direction,
                    'body' => $m->body,
                    'message_type' => $m->message_type,
                    'media_display_type' => $m->media_display_type,
                    'has_media' => $m->hasMedia(),
                    'status' => $m->status,
                    'sent_at' => $m->sent_at?->toIso8601String(),
                    'delivered_at' => $m->delivered_at?->toIso8601String(),
                    'read_at' => $m->read_at?->toIso8601String(),
                    'created_at' => $m->created_at?->toIso8601String(),
                ];

                // Add sender info for outbound messages
                if ($m->direction === 'outbound' && $m->sentByUser) {
                    $item['sent_by'] = [
                        'id' => (int) $m->sentByUser->id,
                        'name' => $m->sentByUser->name ?: $m->sentByUser->email,
                    ];
                }

                // Add template info if applicable
                if ($m->template_name) {
                    $item['template_name'] = $m->template_name;
                }

                // Add attachments if requested
                if ($includeAttachments) {
                    $item['attachments'] = $m->attachments;
                }

                return $item;
            })->values()->toArray();

            // Thread info for context
            $activeConvThread = CommsWhatsAppConversationThread::findActiveForThread($thread->id);
            $threadInfo = [
                'id' => (int) $thread->id,
                'comms_channel_id' => (int) $thread->comms_channel_id,
                'remote_phone_number' => $thread->remote_phone_number,
                'is_unread' => (bool) $thread->is_unread,
                'active_conversation_thread' => $activeConvThread ? [
                    'id' => (int) $activeConvThread->id,
                    'label' => $activeConvThread->label,
                    'started_at' => $activeConvThread->started_at?->toIso8601String(),
                ] : null,
            ];

            return ToolResult::success([
                'thread' => $threadInfo,
                'messages' => $items,
                'count' => count($items),
                'pagination' => $result['pagination'],
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der WhatsApp-Nachrichten: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'query',
            'tags' => ['comms', 'whatsapp', 'messages', 'channel:whatsapp', 'action:list'],
            'read_only' => true,
            'requires_auth' => true,
            'requires_team' => true,
            'risk_level' => 'safe',
            'idempotent' => true,
            'output_schema' => [
                'type' => 'object',
                'description' => 'Nachrichten einer WhatsApp-Konversation mit Thread-Kontext und Pagination.',
                'properties' => [
                    'thread' => ['type' => 'object', 'description' => 'Kontext des WhatsApp-Threads.', 'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Thread-ID.'],
                        'comms_channel_id' => ['type' => 'integer', 'description' => 'Channel-ID.'],
                        'remote_phone_number' => ['type' => ['string', 'null'], 'description' => 'Telefonnummer.'],
                        'is_unread' => ['type' => 'boolean', 'description' => 'Ungelesen?'],
                        'active_conversation_thread' => ['type' => ['object', 'null'], 'description' => 'Aktiver Pseudo-Thread oder null.', 'properties' => [
                            'id' => ['type' => 'integer', 'description' => 'Konversations-Thread-ID.'],
                            'label' => ['type' => ['string', 'null'], 'description' => 'Label.'],
                            'started_at' => ['type' => ['string', 'null'], 'description' => 'Start (ISO 8601).'],
                        ]],
                    ]],
                    'messages' => ['type' => 'array', 'description' => 'Nachrichten. Felder sent_by/template_name/attachments nur bei Bedarf vorhanden.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Nachrichten-ID.'],
                        'thread_id' => ['type' => 'integer', 'description' => 'WhatsApp-Thread-ID.'],
                        'conversation_thread_id' => ['type' => ['integer', 'null'], 'description' => 'Pseudo-Thread-ID oder null.'],
                        'direction' => ['type' => ['string', 'null'], 'description' => '"inbound"/"outbound".'],
                        'body' => ['type' => ['string', 'null'], 'description' => 'Nachrichtentext.'],
                        'message_type' => ['type' => ['string', 'null'], 'description' => 'Nachrichtentyp.'],
                        'media_display_type' => ['type' => ['string', 'null'], 'description' => 'Anzeigetyp für Medien.'],
                        'has_media' => ['type' => 'boolean', 'description' => 'Hat Medienanhänge?'],
                        'status' => ['type' => ['string', 'null'], 'description' => 'Status.'],
                        'sent_at' => ['type' => ['string', 'null'], 'description' => 'Gesendet (ISO 8601).'],
                        'delivered_at' => ['type' => ['string', 'null'], 'description' => 'Zugestellt (ISO 8601).'],
                        'read_at' => ['type' => ['string', 'null'], 'description' => 'Gelesen (ISO 8601).'],
                        'created_at' => ['type' => ['string', 'null'], 'description' => 'Erstellt (ISO 8601).'],
                        'sent_by' => ['type' => 'object', 'description' => 'Nur bei outbound mit User: {id, name}.', 'properties' => [
                            'id' => ['type' => 'integer', 'description' => 'User-ID.'],
                            'name' => ['type' => 'string', 'description' => 'Name oder E-Mail.'],
                        ]],
                        'template_name' => ['type' => 'string', 'description' => 'Nur bei Template-Nachrichten: Template-Name.'],
                        'attachments' => ['type' => 'array', 'description' => 'Nur bei include_attachments=true: Datei-Anhänge (ContextFiles).', 'items' => ['type' => 'object']],
                    ]]],
                    'count' => ['type' => 'integer', 'description' => 'Anzahl zurückgegebener Nachrichten (dieser Seite).'],
                    'pagination' => ['type' => 'object', 'description' => 'Standard-Pagination.', 'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Angewandtes Limit.'],
                        'offset' => ['type' => 'integer', 'description' => 'Angewandter Offset.'],
                        'total' => ['type' => 'integer', 'description' => 'Gesamtzahl passender Datensätze.'],
                        'returned' => ['type' => 'integer', 'description' => 'Anzahl auf dieser Seite.'],
                        'has_more' => ['type' => 'boolean', 'description' => 'Weitere Seiten vorhanden?'],
                    ]],
                ],
            ],
        ];
    }
}
