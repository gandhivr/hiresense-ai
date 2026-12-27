<?php

return [

    // Shared skill taxonomy, also used by the Python AI service.
    'skills_taxonomy' => env('SKILLS_TAXONOMY_PATH', base_path('../ai-service/data/skills.json')),

    'resumes' => [
        'disk' => 'local',          // private disk: storage/app/private
        'max_kb' => 5120,           // 5 MB
        'max_per_user' => 5,
    ],

    'jobs' => [
        'max_skills_per_type' => 30,
        'per_page' => 15,
    ],

    'assessments' => [
        // Draft a technical and an interview round when a job is first published, if an AI model is ready.
        // A recruiter still checks and approves each one.
        'auto_draft' => (bool) env('AUTO_DRAFT_ROUNDS', true),
    ],

    // Demo accounts (password "password") and the demo story. On by default everywhere except
    // production; set HIRESENSE_DEMO_DATA=true to allow them on a production build that only
    // runs on your own computer, such as the local Docker stack. Never on a public server.
    'demo' => [
        'allowed' => filter_var(env('HIRESENSE_DEMO_DATA', env('APP_ENV', 'production') !== 'production'), FILTER_VALIDATE_BOOL),
    ],

    // The admin's activity log. Entries hold IP addresses, so they aren't kept for ever.
    'audit' => [
        'retention_days' => (int) env('AUDIT_RETENTION_DAYS', 90),
    ],

    // The React app's address. Links in emails (password reset, email confirmation) point here.
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/'),

    // Shown on the privacy page: where people can ask about their data. Leave empty to show none.
    'privacy_contact' => env('HIRESENSE_PRIVACY_CONTACT'),

    'ai_service' => [
        'url' => env('AI_SERVICE_URL', 'http://127.0.0.1:8001'),
        'token' => env('AI_SERVICE_TOKEN'),
        'timeout' => (int) env('AI_SERVICE_TIMEOUT', 30),
        // Language-model calls (Phase 6). Keep below RunAiGeneration::$timeout and the queue's retry_after.
        'llm_timeout' => (int) env('AI_LLM_TIMEOUT', 200),
    ],

];
