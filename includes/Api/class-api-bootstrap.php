<?php

/**
 * API Bootstrap - registers all REST API routes.
 */

namespace Escalated\Api;

use Escalated\Support\RouteSwitches;

class Api_Bootstrap
{
    /**
     * Hook into WordPress to register routes on rest_api_init.
     */
    public function register(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
        \Escalated\Support\BrowserExtensions::register();
        if (RouteSwitches::widget_enabled()) {
            (new Widget_Cors)->register();
        }
    }

    /**
     * Instantiate all controllers and register their routes.
     */
    public function register_routes(): void
    {
        $controllers = [
            new Auth_Controller,
            new Ticket_Controller,
            new Attachment_Controller,
            new Department_Controller,
            new Tag_Controller,
            new Canned_Response_Controller,
            new Macro_Controller,
            new Agent_Controller,
            new Automation_Controller,
            new Dashboard_Controller,
            new Api_Token_Controller,
            new Two_Factor_Controller,
            new Sso_Controller,
            new Audit_Log_Controller,
            new Events_Controller,
            new Article_Controller,
            new Article_Category_Controller,
            new Saved_View_Controller,
            new Ticket_Snooze_Controller,
            new Ticket_Split_Controller,
            new Chat_Controller,
            new Skill_Controller,
            new Workflow_Controller,
            new Ticket_Subject_Controller,
            new Newsletter_List_Controller,
            new Newsletter_Template_Controller,
            new Newsletter_Settings_Controller,
            new Newsletter_Controller,
            new Newsletter_Esp_Webhook_Controller,
            // The MCP server (docs/mcp.md). Always registered; it answers
            // 404 until an admin turns MCP on.
            new Mcp_Controller,
            new Extension_Controller,
            // AI assist (docs/ai-assist.md): every route answers 404 while it is off.
            new Ai_Assist_Controller,
        ];

        // Optional public surfaces: registered only while switched on.
        if (RouteSwitches::widget_enabled()) {
            $controllers[] = new Widget_Controller;
            $controllers[] = new Widget_Script_Controller;
            $controllers[] = new Widget_Chat_Controller;
        }
        if (RouteSwitches::guest_routes_enabled()) {
            $controllers[] = new Guest_Controller;
            $controllers[] = new Mobile_Guest_Controller;
        }

        foreach ($controllers as $controller) {
            $controller->register_routes();
        }
    }
}
