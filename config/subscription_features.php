<?php

/*
|--------------------------------------------------------------------------
| Subscription feature catalogue
|--------------------------------------------------------------------------
| Keys are stable API identifiers. A missing key in a legacy subscription
| snapshot remains grandfathered; a key explicitly set to false is denied.
| Limits use null/0 for unlimited and positive integers for a hard cap.
*/

return [
    'onboarding_catalogue' => [
        'business_profile' => ['label' => 'Business profile configuration', 'group' => 'Basic setup'],
        'faq_knowledge' => ['label' => 'Approved FAQs and knowledge setup', 'group' => 'Basic setup'],
        'groq_ai_configuration' => ['label' => 'Groq API and AI configuration', 'group' => 'Basic setup'],
        'basic_automation' => ['label' => 'Basic automation configuration', 'group' => 'Basic setup'],
        'smtp_setup' => ['label' => 'SMTP email setup', 'group' => 'Integrations'],
        'google_calendar_setup' => ['label' => 'Google Calendar setup', 'group' => 'Integrations'],
        'whatsapp_connection_setup' => ['label' => 'WhatsApp connection and verification', 'group' => 'Integrations'],
        'catalog_configuration' => ['label' => 'Products or services catalogue setup', 'group' => 'Advanced setup'],
        'workflow_configuration' => ['label' => 'Workflow configuration', 'group' => 'Advanced setup'],
        'staff_setup' => ['label' => 'Staff setup', 'group' => 'Advanced setup'],
        'end_to_end_testing' => ['label' => 'End-to-end testing', 'group' => 'Advanced setup'],
    ],
    'catalogue' => [
        'workspace_configuration' => ['label' => 'Business profile, hours and holidays', 'group' => 'Workspace'],
        'whatsapp' => ['label' => 'WhatsApp Cloud API connection', 'group' => 'Messaging'],
        'shared_inbox' => ['label' => 'Shared inbox and conversations', 'group' => 'Messaging'],
        'team_collaboration' => ['label' => 'Team assignment and human handover', 'group' => 'Messaging'],
        'ai_assistant' => ['label' => 'Groq AI assistant and approved FAQ answers', 'group' => 'Automation'],
        'faq_management' => ['label' => 'FAQ and business knowledge management', 'group' => 'Automation'],
        'services' => ['label' => 'Services catalogue', 'group' => 'Appointments'],
        'appointments' => ['label' => 'Appointment booking and management', 'group' => 'Appointments'],
        'staff_scheduling' => ['label' => 'Staff profiles and availability schedules', 'group' => 'Appointments'],
        'google_calendar' => ['label' => 'Google Calendar integration', 'group' => 'Integrations'],
        'email_notifications' => ['label' => 'SMTP email integration', 'group' => 'Integrations'],
        'restaurant_operations' => ['label' => 'Restaurant tables and reservations', 'group' => 'Industry modules'],
        'commerce' => ['label' => 'Products, inventory and orders', 'group' => 'Industry modules'],
        'professional_leads' => ['label' => 'Professional service leads', 'group' => 'Industry modules'],
        'business_analytics' => ['label' => 'Business dashboard and usage analytics', 'group' => 'Operations'],
        'data_governance' => ['label' => 'Data export, retention and governance', 'group' => 'Operations'],
        'notifications' => ['label' => 'Team notification inbox and preferences', 'group' => 'Operations'],
    ],

    'route_features' => [
        'business.whatsapp.*' => 'whatsapp',
        'business.profile.*' => 'workspace_configuration',
        'business.hours.*' => 'workspace_configuration',
        'business.holidays.*' => 'workspace_configuration',
        'conversations.take' => 'team_collaboration',
        'conversations.release' => 'team_collaboration',
        'conversations.handover' => 'team_collaboration',
        'conversations.assign' => 'team_collaboration',
        'conversations.close' => 'team_collaboration',
        'conversations.reopen' => 'team_collaboration',
        'conversations.messages.delivery-review' => 'team_collaboration',
        'business.invitations.*' => 'team_collaboration',
        'business.members.*' => 'team_collaboration',
        'conversations.*' => 'shared_inbox',
        'business.faqs.*' => 'faq_management',
        'business.integrations.ai.*' => 'ai_assistant',
        'business.services.*' => 'services',
        'business.appointments.*' => 'appointments',
        'business.staff.*' => 'staff_scheduling',
        'business.calendar.*' => 'google_calendar',
        'business.integrations.email.*' => 'email_notifications',
        'business.restaurant-*.*' => 'restaurant_operations',
        'business.kitchen.*' => 'restaurant_operations',
        'business.products.*' => 'commerce',
        'business.orders.*' => 'commerce',
        'business.leads.*' => 'professional_leads',
        'business.proposals.*' => 'professional_leads',
        'business.notifications.*' => 'notifications',
        'business.data-export' => 'data_governance',
        'business.data-governance.*' => 'data_governance',
    ],

    // Disconnect is account cleanup and must remain available when the paid
    // Google Calendar feature is disabled. Other calendar operations stay gated.
    'route_feature_exemptions' => [
        'business.calendar.disconnect',
        'business.whatsapp.destroy',
        'business.integrations.ai.groq.destroy',
        'business.integrations.email.smtp.destroy',
    ],

    // These operations use the Google Calendar API as part of the booking flow.
    // Appointment cancellation is intentionally excluded so customers can clean
    // up an existing external event even after the integration entitlement ends.
    'additional_route_features' => [
        'business.appointments.availability' => ['google_calendar'],
        'business.appointments.holds.store' => ['google_calendar'],
        'business.appointments.confirm-calendar' => ['google_calendar'],
        'business.appointments.reschedule' => ['google_calendar'],
        // Kitchen status is a restaurant operation on top of commerce orders.
        'business.orders.items.kitchen-status' => ['restaurant_operations'],
    ],
];
