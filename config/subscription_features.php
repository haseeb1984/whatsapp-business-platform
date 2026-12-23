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
];
