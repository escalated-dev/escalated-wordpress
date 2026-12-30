<?php

/**
 * Ticket Controller - full CRUD and ticket operations.
 */

namespace Escalated\Api;

use Escalated\Helpers\Enums;
use Escalated\Helpers\Sanitizer;
use Escalated\Models\Reply;
use Escalated\Models\Tag;
use Escalated\Models\Ticket;
use Escalated\Models\TicketActivity;
use Escalated\Services\AssignmentService;
use Escalated\Services\AttachmentService;
use Escalated\Services\MacroService;
use Escalated\Services\TicketActionRegistry;
use Escalated\Services\TicketMergeService;
use Escalated\Services\TicketService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

class Ticket_Controller extends Base_Controller
{
    /**
     * Route base.
     *
     * @var string
     */
    protected $rest_base = 'tickets';

    /**
     * Regex pattern for ticket reference parameter.
     *
     * @var string
     */
    private const REF_PATTERN = '(?P<ref>[A-Z]+-\d+)';

    /**
     * Register all ticket routes.
     */
    public function register_routes(): void
    {
        // Unmerged tickets to merge into, by reference or subject.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/merge-search',
            [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'merge_search'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'q' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                        'exclude' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    ],
                ],
            ]
        );

        // Merge this ticket into another: {target_reference}.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/merge',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'merge'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'target_reference' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    ],
                ],
            ]
        );

        // List tickets.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base,
            [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'get_items'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => $this->get_collection_params(),
                ],
            ]
        );

        // Create ticket.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base,
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'create_item'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => $this->get_create_params(),
                ],
            ]
        );

        // Show single ticket.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN,
            [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => [$this, 'get_item'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                    ],
                ],
            ]
        );

        // Add reply.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/reply',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'add_reply'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'body' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => [Sanitizer::class, 'sanitize_html'],
                        ],
                        // escalated-laravel's agent API: a note posted to /reply.
                        'is_internal_note' => [
                            'type' => 'boolean',
                            'default' => false,
                        ],
                    ],
                ],
            ]
        );

        // Add internal note.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/note',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'add_note'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'body' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => [Sanitizer::class, 'sanitize_html'],
                        ],
                    ],
                ],
            ]
        );

        // Change status.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/status',
            [
                [
                    // PATCH as escalated-laravel's API; POST kept for existing clients.
                    'methods' => 'POST, PATCH',
                    'callback' => [$this, 'change_status'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'status' => [
                            'required' => false,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                    ],
                ],
            ]
        );

        // Change priority.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/priority',
            [
                [
                    // PATCH as escalated-laravel's API; POST kept for existing clients.
                    'methods' => 'POST, PATCH',
                    'callback' => [$this, 'change_priority'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'priority' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                    ],
                ],
            ]
        );

        // Assign agent.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/assign',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'assign_agent'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'agent_id' => [
                            'required' => true,
                            'type' => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );

        // Manage tags.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/tags',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'manage_tags'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'add' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'default' => [],
                        ],
                        'remove' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'default' => [],
                        ],
                        // escalated-laravel's shape: the ticket's full tag set.
                        'tag_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                        ],
                    ],
                ],
            ]
        );

        // Toggle follow.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/follow',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'toggle_follow'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                    ],
                ],
            ]
        );

        // Apply macro.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/macro',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'apply_macro'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        // macro_id is checked in apply_macro(): the staff API
                        // contract answers a missing or non-integer id with 422,
                        // where REST arg validation would answer 400.
                    ],
                ],
            ]
        );

        // Trigger a custom (host-defined) ticket action.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN.'/actions/(?P<action>[A-Za-z0-9_-]+)',
            [
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => [$this, 'trigger_custom_action'],
                    'permission_callback' => [$this, 'token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'action' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'payload' => [
                            'type' => 'object',
                            'default' => [],
                        ],
                    ],
                ],
            ]
        );

        // Soft delete.
        register_rest_route(
            $this->namespace,
            '/'.$this->rest_base.'/'.self::REF_PATTERN,
            [
                [
                    'methods' => WP_REST_Server::DELETABLE,
                    'callback' => [$this, 'delete_item'],
                    'permission_callback' => [$this, 'admin_token_permissions_check'],
                    'args' => [
                        'ref' => [
                            'required' => true,
                            'type' => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * List tickets with filters and pagination.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function get_items($request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $filters = ['open' => $request->get_param('open') === '1'];
        if ($request->has_param('updated_since')) {
            $since = $request->get_param('updated_since');
            if (! is_string($since) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D', $since) || rest_parse_date($since) === false) {
                return $this->invalid('updated_since');
            }
            $filters['updated_since'] = (new \DateTimeImmutable($since))->setTimezone(wp_timezone())->format('Y-m-d H:i:s');
        }

        if ($request->has_param('status')) {
            $status = sanitize_text_field($request->get_param('status'));
            if (array_key_exists($status, Enums::ticket_statuses())) {
                $filters['status'] = $status;
            }
        }

        if ($request->has_param('priority')) {
            $priority = sanitize_text_field($request->get_param('priority'));
            if (array_key_exists($priority, Enums::ticket_priorities())) {
                $filters['priority'] = $priority;
            }
        }

        if ($request->has_param('assigned_to')) {
            $filters['assigned_to'] = absint($request->get_param('assigned_to'));
        }

        if ($request->has_param('unassigned')) {
            $filters['unassigned'] = rest_sanitize_boolean($request->get_param('unassigned'));
        }

        if ($request->has_param('department_id')) {
            $filters['department_id'] = absint($request->get_param('department_id'));
        }

        if ($request->has_param('search')) {
            $filters['search'] = sanitize_text_field($request->get_param('search'));
        }

        if ($request->has_param('sla_breached')) {
            $filters['sla_breached'] = rest_sanitize_boolean($request->get_param('sla_breached'));
        }

        if ($request->has_param('tag_ids')) {
            $tag_ids = $request->get_param('tag_ids');
            if (is_array($tag_ids)) {
                $filters['tag_ids'] = array_map('absint', $tag_ids);
            }
        }

        if ($request->has_param('requester_id')) {
            $filters['requester_id'] = absint($request->get_param('requester_id'));
        }

        if ($request->has_param('ticket_type')) {
            $ticket_type = sanitize_text_field($request->get_param('ticket_type'));
            if (in_array($ticket_type, ['question', 'problem', 'incident', 'task'], true)) {
                $filters['ticket_type'] = $ticket_type;
            }
        }

        // escalated-laravel's "following": only tickets the caller follows.
        if ($request->has_param('following')) {
            $filters['followed_by'] = $user_id;
        }

        if ($request->has_param('sort_by')) {
            $filters['sort_by'] = sanitize_text_field($request->get_param('sort_by'));
        }

        if ($request->has_param('sort_dir')) {
            $filters['sort_dir'] = sanitize_text_field($request->get_param('sort_dir'));
        }

        if ($request->has_param('per_page')) {
            $filters['per_page'] = (int) $request->get_param('per_page');
            if ($filters['per_page'] < 1 || $filters['per_page'] > 100) {
                return $this->invalid('per_page');
            }
        }

        if ($request->has_param('page')) {
            $filters['page'] = max(1, absint($request->get_param('page')));
        }

        foreach (['account_type', 'account_id'] as $field) {
            if ($request->has_param($field)) {
                $filters[$field] = $request->get_param($field);
            }
        }
        $result = Ticket::all($filters);

        $items = Ticket::enrich_many($result['items']);

        return $this->success([
            'data' => array_map([$this, 'summary'], $items),
            'meta' => [
                'total' => (int) $result['total'],
                'per_page' => (int) $result['per_page'],
                'current_page' => (int) $result['current_page'],
                'last_page' => max(1, (int) ceil($result['total'] / max(1, $result['per_page']))),
            ],
            'items' => $items,
            'total' => $result['total'],
            'per_page' => $result['per_page'],
            'current_page' => $result['current_page'],
            'total_pages' => (int) ceil($result['total'] / max(1, $result['per_page'])),
        ]);
    }

    /**
     * Create a new ticket.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function create_item($request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $subject = sanitize_text_field($request->get_param('subject'));
        if (empty($subject)) {
            return $this->error('escalated_missing_subject', __('Subject is required.', 'escalated'), 422);
        }

        $description = Sanitizer::sanitize_html($request->get_param('description'));
        if (empty($description)) {
            return $this->error('escalated_missing_description', __('Description is required.', 'escalated'), 422);
        }

        $priority = sanitize_text_field($request->get_param('priority')) ?: 'medium';
        if (! array_key_exists($priority, Enums::ticket_priorities())) {
            return $this->error('escalated_invalid_priority', __('Invalid priority value.', 'escalated'), 422);
        }

        $data = [
            'reference' => Ticket::generate_reference(),
            'requester_id' => $request->has_param('requester_id') ? absint($request->get_param('requester_id')) : $user_id,
            'subject' => $subject,
            'description' => $description,
            'status' => 'open',
            'priority' => $priority,
            'channel' => sanitize_text_field($request->get_param('channel')) ?: 'api',
        ];

        if ($request->has_param('department_id')) {
            $data['department_id'] = absint($request->get_param('department_id'));
        }

        if ($request->has_param('assigned_to')) {
            $data['assigned_to'] = absint($request->get_param('assigned_to'));
            if ($data['assigned_to'] && ! \Escalated\Services\TicketAccess::is_staff($data['assigned_to'])) {
                return $this->invalid('assigned_to');
            }
        }

        if ($request->has_param('ticket_type')) {
            $type = $request->get_param('ticket_type');
            if (! in_array($type, ['question', 'incident', 'problem', 'task'], true)) {
                return $this->error('escalated_invalid_type', __('Invalid ticket type.', 'escalated'), 422);
            }
            $data['ticket_type'] = $type;
        }
        try {
            $ticket_id = Ticket::create($data);
        } catch (\InvalidArgumentException $e) {
            return $this->error('escalated_ticket_access', $e->getMessage(), 403);
        }

        if ($ticket_id === false) {
            return $this->error('escalated_create_failed', __('Failed to create ticket.', 'escalated'), 500);
        }

        $ticket = Ticket::find($ticket_id);

        // Attach tags if provided.
        if ($request->has_param('tag_ids')) {
            $tag_ids = $request->get_param('tag_ids');
            if (is_array($tag_ids)) {
                foreach (array_map('absint', $tag_ids) as $tag_id) {
                    Tag::attach($ticket_id, $tag_id);
                }
            }
        }

        return $this->success([
            'message' => __('Ticket created successfully.', 'escalated'),
            'data' => $this->detail(Ticket::enrich($ticket), $user_id, Tag::for_ticket($ticket_id), []),
            'ticket' => Ticket::enrich($ticket),
        ], 201);
    }

    /**
     * Get a single ticket with replies, tags, and activities.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function get_item($request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ref = sanitize_text_field($request->get_param('ref'));
        $ticket = Ticket::find_by_reference($ref);

        if (! $ticket) {
            return $this->error('escalated_not_found', __('Ticket not found.', 'escalated'), 404);
        }

        $replies = Reply::for_ticket($ticket->id);
        $tags = Tag::for_ticket($ticket->id);
        $raw_activities = TicketActivity::for_ticket($ticket->id);

        // Add human-readable timestamps to activities.
        $activities = array_map(function ($activity) {
            if (! empty($activity->created_at)) {
                $activity->created_at_human = human_time_diff(
                    strtotime($activity->created_at),
                    current_time('timestamp')
                ).' '.__('ago', 'escalated');
            } else {
                $activity->created_at_human = null;
            }

            return $activity;
        }, $raw_activities);

        // Load attachments for the ticket and each reply.
        $attachment_service = new AttachmentService;
        $ticket_attachments = AttachmentService::format_many(
            $attachment_service->get_for('ticket', $ticket->id)
        );

        // Enrich replies with author info and attachments.
        foreach ($replies as &$reply) {
            if (! empty($reply->author_id)) {
                $author = get_userdata((int) $reply->author_id);
                $reply->author = $author ? [
                    'id' => $author->ID,
                    'display_name' => $author->display_name,
                    'email' => $author->user_email,
                ] : null;
            }
            $reply->attachments = AttachmentService::format_many(
                $attachment_service->get_for('reply', $reply->id)
            );
        }
        unset($reply);

        // Requester info.
        $requester = null;
        $requester_data = ! empty($ticket->requester_id) ? get_userdata((int) $ticket->requester_id) : null;
        if ($requester_data) {
            $requester = [
                'id' => $requester_data->ID,
                'display_name' => $requester_data->display_name,
                'email' => $requester_data->user_email,
            ];
        }

        // Assigned agent info.
        $assigned = null;
        $assigned_data = ! empty($ticket->assigned_to) ? get_userdata((int) $ticket->assigned_to) : null;
        if ($assigned_data) {
            $assigned = [
                'id' => $assigned_data->ID,
                'display_name' => $assigned_data->display_name,
                'email' => $assigned_data->user_email,
            ];
        }

        $enriched = Ticket::enrich($ticket);
        $enriched->custom_actions = $this->custom_actions_for($enriched, $user_id);

        return $this->success([
            'data' => $this->detail($enriched, $user_id, $tags, $replies),
            'ticket' => $enriched,
            'requester' => $requester,
            'assigned' => $assigned,
            'replies' => $replies,
            'tags' => $tags,
            'activities' => $activities,
            'attachments' => $ticket_attachments,
        ]);
    }

    /**
     * Add a reply to a ticket, or an internal note when is_internal_note is
     * set (escalated-laravel's agent API takes notes on this endpoint).
     *
     * A note is stored as a note, fires note.created and is never sent to
     * the customer; only a public reply fires reply.created.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function add_reply(WP_REST_Request $request)
    {
        if (rest_sanitize_boolean($request->get_param('is_internal_note'))) {
            return $this->add_note($request);
        }

        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $body = Sanitizer::sanitize_html($request->get_param('body'));
        if (empty($body)) {
            return $this->error('escalated_missing_body', __('Reply body is required.', 'escalated'), 422);
        }

        $reply = (new TicketService)->reply((int) $ticket->id, $user_id, $body);

        // Bump the ticket's updated_at, as this endpoint always has.
        Ticket::update($ticket->id, []);

        return $this->success([
            'message' => __('Reply added successfully.', 'escalated'),
            'reply' => $reply,
            'data' => $this->reply_data($reply, $user_id),
        ], 201);
    }

    /**
     * Add an internal note to a ticket.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function add_note(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $body = Sanitizer::sanitize_html($request->get_param('body'));
        if (empty($body)) {
            return $this->error('escalated_missing_body', __('Note body is required.', 'escalated'), 422);
        }

        $note = (new TicketService)->add_note((int) $ticket->id, $user_id, $body);

        return $this->success([
            'message' => __('Internal note added successfully.', 'escalated'),
            'note' => $note,
            'reply' => $note,
            'data' => $this->reply_data($note, $user_id),
        ], 201);
    }

    /**
     * The reply shape escalated-laravel's API returns under "data".
     */
    private function reply_data(object $reply, int $user_id): array
    {
        $author = get_userdata($user_id);

        return [
            'id' => (int) $reply->id,
            'body' => $reply->body,
            'is_internal_note' => (bool) $reply->is_internal_note,
            'author' => ['id' => $user_id, 'name' => $author ? $author->display_name : ''],
            'created_at' => self::iso($reply->created_at),
        ];
    }

    /**
     * Change a ticket's status.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function change_status(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $new_status = sanitize_text_field((string) $request->get_param('status'));
        if ($new_status === $ticket->status) {
            return $this->success(['message' => 'Status updated.', 'status' => $new_status, 'ticket' => Ticket::enrich($ticket)]);
        }

        if (! array_key_exists($new_status, Enums::ticket_statuses()) || ! Enums::can_transition($ticket->status, $new_status)) {
            return $this->invalid('status');
        }

        // The ticket screen's path: timestamps, activity log and the status
        // hooks (workflows, webhooks, notifications).
        $updated_ticket = (new TicketService)->change_status((int) $ticket->id, $new_status, $user_id);

        return $this->success([
            'message' => 'Status updated.',
            'status' => $new_status,
            'ticket' => Ticket::enrich($updated_ticket),
        ]);
    }

    /**
     * Change a ticket's priority.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function change_priority(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $new_priority = sanitize_text_field($request->get_param('priority'));

        if (! array_key_exists($new_priority, Enums::ticket_priorities())) {
            return $this->error('escalated_invalid_priority', __('Invalid priority value.', 'escalated'), 422);
        }

        // The ticket screen's path: activity log and the priority hooks.
        $updated_ticket = (new TicketService)->change_priority((int) $ticket->id, $new_priority, $user_id);

        return $this->success([
            'message' => 'Priority updated.',
            'priority' => $new_priority,
            'ticket' => Ticket::enrich($updated_ticket),
        ]);
    }

    /**
     * Assign an agent to a ticket.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function assign_agent(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $agent_id = absint($request->get_param('agent_id'));

        // Validate agent exists.
        $agent = get_userdata($agent_id);
        if (! $agent) {
            return $this->invalid('agent_id');
        }

        // Verify user has an agent or admin role.
        $valid_roles = array_intersect($agent->roles, ['escalated_agent', 'escalated_admin', 'administrator']);
        if (empty($valid_roles)) {
            return $this->invalid('agent_id');
        }

        try {
            (new AssignmentService)->assign((int) $ticket->id, $agent_id, $user_id);
        } catch (\InvalidArgumentException $e) {
            return $this->error('escalated_invalid_assignment', $e->getMessage(), 422);
        }

        $updated_ticket = Ticket::find($ticket->id);

        return $this->success([
            'message' => 'Ticket assigned.',
            'ticket' => Ticket::enrich($updated_ticket),
        ]);
    }

    /**
     * Add and/or remove tags from a ticket.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function manage_tags(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $add_ids = $request->get_param('add') ?: [];
        $remove_ids = $request->get_param('remove') ?: [];

        // escalated-laravel's shape: tag_ids is the ticket's full tag set.
        $tag_ids = $request->get_param('tag_ids');
        if (is_array($tag_ids)) {
            $wanted = array_values(array_unique(array_map('absint', $tag_ids)));
            foreach ($wanted as $tag_id) {
                if (! Tag::find($tag_id)) {
                    return $this->error('escalated_invalid_tag', __('Tag not found.', 'escalated'), 422);
                }
            }
            $current = array_map(static fn ($tag) => (int) $tag->id, Tag::for_ticket($ticket->id));
            $add_ids = array_merge((array) $add_ids, array_diff($wanted, $current));
            $remove_ids = array_merge((array) $remove_ids, array_diff($current, $wanted));
        }

        if (! is_array($add_ids)) {
            $add_ids = [];
        }
        if (! is_array($remove_ids)) {
            $remove_ids = [];
        }

        // Add tags.
        foreach (array_map('absint', $add_ids) as $tag_id) {
            if ($tag_id > 0) {
                $tag = Tag::find($tag_id);
                if ($tag) {
                    Tag::attach($ticket->id, $tag_id);

                    TicketActivity::create([
                        'ticket_id' => $ticket->id,
                        'causer_id' => $user_id,
                        'type' => 'tag_added',
                        'properties' => ['tag_id' => $tag_id, 'tag_name' => $tag->name],
                    ]);
                }
            }
        }

        // Remove tags.
        foreach (array_map('absint', $remove_ids) as $tag_id) {
            if ($tag_id > 0) {
                $tag = Tag::find($tag_id);
                if ($tag) {
                    Tag::detach($ticket->id, $tag_id);

                    TicketActivity::create([
                        'ticket_id' => $ticket->id,
                        'causer_id' => $user_id,
                        'type' => 'tag_removed',
                        'properties' => ['tag_id' => $tag_id, 'tag_name' => $tag->name],
                    ]);
                }
            }
        }

        $tags = Tag::for_ticket($ticket->id);

        return $this->success([
            'message' => __('Tags updated successfully.', 'escalated'),
            'tags' => $tags,
        ]);
    }

    /**
     * Toggle follow/unfollow on a ticket for the authenticated user.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function toggle_follow(WP_REST_Request $request)
    {
        $wpdb = \Escalated\Escalated::db();

        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $table = \Escalated\Escalated::table('ticket_followers');

        // Check current follow status.
        $exists = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE ticket_id = %d AND user_id = %d",
                $ticket->id,
                $user_id
            )
        );

        if ($exists) {
            // Unfollow.
            $wpdb->delete($table, [
                'ticket_id' => $ticket->id,
                'user_id' => $user_id,
            ]);

            return $this->success([
                'message' => __('Unfollowed ticket.', 'escalated'),
                'following' => false,
            ]);
        }

        // Follow.
        $wpdb->insert($table, [
            'ticket_id' => $ticket->id,
            'user_id' => $user_id,
            'created_at' => current_time('mysql'),
        ]);

        return $this->success([
            'message' => __('Following ticket.', 'escalated'),
            'following' => true,
        ]);
    }

    /**
     * Apply a macro to a ticket.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function apply_macro(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $raw = $request->get_param('macro_id');
        $macro_id = (is_int($raw) || (is_string($raw) && ctype_digit($raw))) ? (int) $raw : 0;

        if ($macro_id < 1) {
            return $this->error('escalated_missing_macro', __('Macro ID is required.', 'escalated'), 422);
        }

        $macro = \Escalated\Models\Macro::find($macro_id);
        if (! $macro || (! $macro->is_shared && (int) $macro->created_by !== $user_id)) {
            return $this->error('escalated_not_found', __('Macro not found.', 'escalated'), 404);
        }

        $grants = \Escalated\Support\AccessEnforcer::tool_permissions($user_id);
        foreach (json_decode($macro->actions, true) ?: [] as $action) {
            if (($action['type'] ?? '') === 'assign_to') {
                $target = absint($action['value'] ?? 0);
                if (! \Escalated\Services\TicketAccess::is_staff($target) || ! \Escalated\Services\TicketAccess::can_receive((int) $ticket->id, $target)) {
                    return $this->invalid('agent_id');
                }
            }
            $needed = match ($action['type'] ?? '') {
                'note' => 'reply.create_internal',
                'reply' => 'reply.create',
                'assign_to' => 'ticket.assign',
                'change_status' => in_array($action['value'] ?? '', \Escalated\Support\RoutePermissions::CLOSING_STATUSES, true) ? 'ticket.close' : 'ticket.edit',
                default => 'ticket.edit',
            };
            if (! in_array($needed, $grants, true)) {
                return $this->error('escalated_forbidden', __('Permission denied.', 'escalated'), 403);
            }
        }
        $updated_ticket = (new MacroService)->apply($macro, (int) $ticket->id, $user_id);

        return $this->success([
            'message' => sprintf('Macro "%s" applied.', $macro->name),
            'ticket' => Ticket::enrich($updated_ticket),
        ]);
    }

    /**
     * Trigger a host-defined custom ticket action.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function trigger_custom_action(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $action_key = sanitize_text_field($request->get_param('action'));
        $action = TicketActionRegistry::find($action_key);

        if ($action === null || ! TicketActionRegistry::is_visible($action, $ticket, $user_id)) {
            return $this->error('escalated_action_not_found', __('Custom action not found.', 'escalated'), 404);
        }

        if (! TicketActionRegistry::is_enabled($action, $ticket, $user_id)) {
            return $this->error('escalated_action_disabled', __('Custom action is not enabled.', 'escalated'), 403);
        }

        $payload = (array) $request->get_param('payload');
        $metadata = TicketActionRegistry::metadata($action, $ticket, $user_id);

        /**
         * Fires when an agent triggers a custom ticket action. Host plugins
         * hook this to do their own work (CRM sync, etc.).
         *
         * @param  object  $ticket  The ticket.
         * @param  string  $action_key  The triggered action key.
         * @param  int  $user_id  The agent who triggered it.
         * @param  array  $payload  Optional payload from the request.
         * @param  array  $metadata  Action metadata.
         */
        do_action('escalated_ticket_action_triggered', $ticket, $action_key, $user_id, $payload, $metadata);

        return $this->success([
            'message' => __('Custom action dispatched.', 'escalated'),
            'action' => $action_key,
        ]);
    }

    /**
     * Serialize the visible custom actions for a ticket, adding url + method.
     *
     * @return array<int, array<string, mixed>>
     */
    private function custom_actions_for(object $ticket, int $user_id): array
    {
        return array_map(function (array $action) use ($ticket) {
            $action['url'] = rest_url($this->namespace.'/'.$this->rest_base.'/'.$ticket->reference.'/actions/'.$action['key']);
            $action['method'] = 'post';

            return $action;
        }, TicketActionRegistry::visible_for($ticket, $user_id));
    }

    /**
     * Soft delete a ticket.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return WP_REST_Response|\WP_Error
     */
    public function delete_item($request)
    {
        $user_id = $this->check_token_permission($request, 'admin');

        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $ticket = $this->resolve_ticket($request);
        if (is_wp_error($ticket)) {
            return $ticket;
        }

        $deleted = Ticket::delete($ticket->id);

        if (! $deleted) {
            return $this->error('escalated_delete_failed', __('Failed to delete ticket.', 'escalated'), 500);
        }

        // Log activity.
        TicketActivity::create([
            'ticket_id' => $ticket->id,
            'causer_id' => $user_id,
            'type' => 'closed',
            'properties' => ['action' => 'soft_deleted'],
        ]);

        return $this->success([
            'message' => __('Ticket deleted successfully.', 'escalated'),
        ]);
    }

    /**
     * Resolve a ticket from the request reference parameter.
     *
     * @param  WP_REST_Request  $request  The incoming request.
     * @return object|\WP_Error The ticket object or WP_Error if not found.
     */
    /**
     * GET /tickets/merge-search?q=: unmerged tickets the caller can see.
     */
    public function merge_search(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);
        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }

        $exclude = (string) $request->get_param('exclude');
        $excluded = $exclude !== '' ? Ticket::find_by_reference($exclude) : null;

        return $this->success([
            'tickets' => (new TicketMergeService)->search((string) $request->get_param('q'), $excluded ? (int) $excluded->id : null),
        ]);
    }

    /**
     * POST /tickets/{ref}/merge: merge this ticket into target_reference.
     * Needs tickets:update and the ticket.merge permission.
     */
    public function merge(WP_REST_Request $request)
    {
        $user_id = $this->check_token_permission($request);
        if ($user_id === null) {
            return $this->error('escalated_unauthorized', __('Unauthorized.', 'escalated'), 401);
        }
        if (! user_can($user_id, 'escalated_ticket_merge')) {
            return $this->error('escalated_forbidden', __('You do not have permission to merge tickets.', 'escalated'), 403);
        }

        $source = $this->resolve_ticket($request);
        if (is_wp_error($source)) {
            return $source;
        }

        $target = Ticket::find_by_reference(strtoupper(trim((string) $request->get_param('target_reference'))));
        if (! $target || ! empty($target->merged_into_id)) {
            return $this->error('escalated_not_found', __('Target ticket not found.', 'escalated'), 404);
        }

        try {
            $target = (new TicketMergeService)->merge($source, $target, $user_id);
        } catch (\InvalidArgumentException $e) {
            return $this->error('escalated_merge_refused', $e->getMessage(), 422);
        }

        return $this->success([
            'message' => sprintf(
                /* translators: 1: source reference, 2: target reference */
                __('%1$s was merged into %2$s.', 'escalated'),
                $source->reference,
                $target->reference
            ),
            'ticket' => Ticket::enrich($target),
        ]);
    }

    private function resolve_ticket(WP_REST_Request $request)
    {
        $ref = sanitize_text_field($request->get_param('ref'));
        $ticket = Ticket::find_by_reference($ref);

        if (! $ticket) {
            return $this->error('escalated_not_found', __('Ticket not found.', 'escalated'), 404);
        }

        return $ticket;
    }

    /**
     * Get the query params for collections.
     */
    public function get_collection_params(): array
    {
        return [
            'status' => [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'priority' => [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'assigned_to' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
            ],
            'unassigned' => [
                'type' => 'boolean',
            ],
            'department_id' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
            ],
            'search' => [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'sla_breached' => [
                'type' => 'boolean',
            ],
            'tag_ids' => [
                'type' => 'array',
                'items' => ['type' => 'integer'],
            ],
            'requester_id' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
            ],
            'sort_by' => [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'sort_dir' => [
                'type' => 'string',
                'enum' => ['ASC', 'DESC', 'asc', 'desc'],
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'per_page' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'default' => 20,
            ],
            'page' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'default' => 1,
            ],
        ];
    }

    /**
     * Get the params for ticket creation.
     */
    private function get_create_params(): array
    {
        return [
            'subject' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'description' => [
                'required' => true,
                'type' => 'string',
                'sanitize_callback' => [Sanitizer::class, 'sanitize_html'],
            ],
            'priority' => [
                'type' => 'string',
                'default' => 'medium',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'department_id' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
            ],
            'assigned_to' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
            ],
            'requester_id' => [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
            ],
            'channel' => [
                'type' => 'string',
                'default' => 'api',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'tag_ids' => [
                'type' => 'array',
                'items' => ['type' => 'integer'],
            ],
        ];
    }

    private function invalid(string $field): WP_REST_Response
    {
        $message = __('Invalid value.', 'escalated');

        return new WP_REST_Response(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }

    private static function iso($date): ?string
    {
        return empty($date) || str_starts_with($date, '0000-00-00') ? null : get_gmt_from_date($date, 'c');
    }

    private function summary(object $ticket): array
    {
        $wpdb = \Escalated\Escalated::db();
        $department = empty($ticket->department_id) ? null : \Escalated\Models\Department::find($ticket->department_id);
        $agent = empty($ticket->assigned_to) ? null : get_userdata($ticket->assigned_to);
        $replies = \Escalated\Escalated::table('replies');
        $last = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(created_at) FROM {$replies} WHERE ticket_id = %d AND deleted_at IS NULL AND type = 'reply'
            AND is_internal_note = 0 AND COALESCE(author_id, 0) = %d", $ticket->id, (int) $ticket->requester_id
        ));

        return [
            'id' => (int) $ticket->id,
            'reference' => $ticket->reference,
            'subject' => $ticket->subject,
            'ticket_type' => $ticket->ticket_type ?: 'question',
            'status' => $ticket->status,
            'status_label' => Enums::ticket_statuses()[$ticket->status]['label'] ?? $ticket->status,
            'priority' => $ticket->priority,
            'priority_label' => Enums::ticket_priorities()[$ticket->priority]['label'] ?? $ticket->priority,
            'requester' => [
                'id' => $ticket->requester_id ? (int) $ticket->requester_id : null,
                'kind' => $ticket->requester_id ? 'user' : 'guest',
                'name' => $ticket->requester_name,
                'email' => $ticket->requester_email,
            ],
            'assignee' => $agent ? ['id' => $agent->ID, 'name' => $agent->display_name] : null,
            'department' => $department ? ['id' => (int) $department->id, 'name' => $department->name] : null,
            'sla_breached' => ! empty($ticket->sla_first_response_breached) || ! empty($ticket->sla_resolution_breached),
            'last_customer_reply_at' => self::iso($last),
            'last_reply_at' => self::iso($ticket->last_reply_at),
            'created_at' => self::iso($ticket->created_at),
            'updated_at' => self::iso($ticket->updated_at),
        ];
    }

    private function detail(object $ticket, int $user, array $tags, array $replies): array
    {
        $wpdb = \Escalated\Escalated::db();
        $table = \Escalated\Escalated::table('ticket_followers');
        $followers = $wpdb->get_col($wpdb->prepare("SELECT user_id FROM {$table} WHERE ticket_id = %d", $ticket->id));
        $metadata = json_decode((string) $ticket->metadata);

        return $this->summary($ticket) + [
            'description' => (string) $ticket->description,
            'channel' => $ticket->channel ?: 'web',
            'metadata' => $metadata,
            'external_reference' => $metadata->external_reference ?? null,
            'tags' => array_map(static fn ($tag) => ['id' => (int) $tag->id, 'name' => $tag->name, 'color' => $tag->color], $tags),
            'sla' => [
                'first_response_due_at' => self::iso($ticket->first_response_due_at),
                'first_response_at' => self::iso($ticket->first_response_at),
                'first_response_breached' => (bool) $ticket->sla_first_response_breached,
                'resolution_due_at' => self::iso($ticket->resolution_due_at),
                'resolution_breached' => (bool) $ticket->sla_resolution_breached,
            ],
            'is_following' => in_array($user, array_map('intval', $followers), true),
            'followers_count' => count($followers),
            'custom_actions' => $ticket->custom_actions ?? $this->custom_actions_for($ticket, $user),
            'resolved_at' => self::iso($ticket->resolved_at),
            'closed_at' => self::iso($ticket->closed_at),
            'replies' => array_map(static function ($reply) {
                $author = $reply->author ?? null;

                return [
                    'id' => (int) $reply->id,
                    'body' => $reply->body,
                    'is_internal_note' => (bool) $reply->is_internal_note,
                    'is_pinned' => (bool) $reply->is_pinned,
                    'author' => $author ? ['id' => $author['id'], 'name' => $author['display_name']] : null,
                    'created_at' => self::iso($reply->created_at),
                ];
            }, $replies),
        ];
    }
}
