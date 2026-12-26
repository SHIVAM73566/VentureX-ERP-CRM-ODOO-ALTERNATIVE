<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitrix24-equivalent unified workspace suite (7 modules).
 *
 * Additive only: new tables with company_id tenant scoping. Never alters or
 * deletes existing ERP/CRM tables or records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_omnichannel_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('channel', 24); // web_form | whatsapp | email | instagram | facebook | voip
            $table->string('direction', 12)->default('inbound');
            $table->string('external_ref', 128)->nullable();
            $table->string('contact_email', 190)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('subject', 190)->nullable();
            $table->text('body');
            $table->dateTime('timeline_at');
            $table->unsignedBigInteger('related_customer_id')->nullable();
            $table->unsignedBigInteger('related_lead_id')->nullable();
            $table->string('status', 24)->default('new');
            $table->timestamps();

            $table->index(['company_id', 'channel', 'timeline_at'], 'vx_omni_channel_time_idx');
        });

        Schema::create('workspace_contact_merges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->string('target_type', 40);
            $table->unsignedBigInteger('target_id');
            $table->string('reason', 190)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'source_type', 'source_id'], 'vx_contact_merge_src_idx');
        });

        Schema::create('workspace_pipelines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name', 120);
            $table->string('kind', 24)->default('deal'); // deal | spa
            $table->json('stages');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'vx_ws_pipeline_name_unique');
        });

        Schema::create('workspace_robots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name', 120);
            $table->string('trigger_event', 48); // deal_stage_changed | order_stage_changed
            $table->string('trigger_stage', 64);
            $table->json('conditions')->nullable();
            $table->json('actions');
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'trigger_event', 'trigger_stage', 'enabled'], 'vx_robots_trigger_idx');
        });

        Schema::create('workspace_robot_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('robot_id');
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->string('status', 24)->default('completed');
            $table->json('actions_taken')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'robot_id'], 'vx_robot_runs_robot_idx');
        });

        Schema::create('workspace_spa_definitions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('key', 64);
            $table->string('name', 160);
            $table->json('stages');
            $table->json('form_fields')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->unique(['company_id', 'key'], 'vx_spa_def_unique');
        });

        Schema::create('workspace_spa_entities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('definition_id');
            $table->string('title', 190);
            $table->string('stage', 64);
            $table->json('payload')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'definition_id', 'stage'], 'vx_spa_entity_stage_idx');
        });

        Schema::create('workspace_projects', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name', 160);
            $table->string('status', 24)->default('active');
            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'vx_ws_projects_status_idx');
        });

        Schema::create('workspace_sprints', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('project_id');
            $table->string('name', 120);
            $table->date('starts_at');
            $table->date('ends_at');
            $table->string('status', 24)->default('planned');
            $table->timestamps();

            $table->index(['company_id', 'project_id'], 'vx_ws_sprints_project_idx');
        });

        Schema::create('workspace_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('sprint_id')->nullable();
            $table->string('title', 190);
            $table->text('description')->nullable();
            $table->string('status', 24)->default('todo'); // todo | in_progress | done
            $table->string('kanban_stage', 48)->default('To Do');
            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            $table->unsignedBigInteger('depends_on_task_id')->nullable();
            $table->unsignedBigInteger('assignee_id')->nullable();
            $table->string('linked_type', 40)->nullable(); // deal | order | ticket
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->unsignedInteger('estimate_minutes')->default(0);
            $table->timestamps();

            $table->index(['company_id', 'project_id', 'status'], 'vx_ws_tasks_project_status_idx');
            $table->index(['company_id', 'assignee_id', 'due_date'], 'vx_ws_tasks_assignee_idx');
        });

        Schema::create('workspace_activity_feed', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('type', 24); // announcement | poll | badge | post
            $table->string('title', 190);
            $table->text('body')->nullable();
            $table->json('options')->nullable();
            $table->json('votes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'type', 'created_at'], 'vx_ws_feed_idx');
        });

        Schema::create('workspace_chat_rooms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('name', 160);
            $table->string('kind', 16)->default('group'); // direct | group
            $table->json('participant_ids')->nullable();
            $table->boolean('webrtc_enabled')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'kind'], 'vx_ws_chat_rooms_idx');
        });

        Schema::create('workspace_chat_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('room_id');
            $table->unsignedBigInteger('sender_id')->nullable();
            $table->text('body');
            $table->string('attachment_ref', 190)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'room_id', 'id'], 'vx_ws_chat_msgs_idx');
        });

        Schema::create('workspace_calendar_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('title', 190);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->json('attendees')->nullable();
            $table->string('location', 190)->nullable();
            $table->boolean('webrtc_room')->default(false);
            $table->timestamps();

            $table->index(['company_id', 'starts_at'], 'vx_ws_calendar_idx');
        });

        Schema::create('workspace_drive_files', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('folder', 120)->default('Shared');
            $table->string('name', 190);
            $table->unsignedInteger('version')->default(1);
            $table->string('mime_type', 120)->nullable();
            $table->string('content_ref', 255)->nullable();
            $table->string('sha256', 64)->nullable();
            $table->unsignedBigInteger('parent_file_id')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'folder', 'name'], 'vx_ws_drive_idx');
        });

        Schema::create('workspace_time_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('task_id')->nullable();
            $table->date('log_date');
            $table->dateTime('clock_in')->nullable();
            $table->dateTime('clock_out')->nullable();
            $table->unsignedInteger('minutes')->default(0);
            $table->string('report_type', 16)->default('daily'); // daily | weekly
            $table->string('approval_status', 24)->default('pending');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'employee_id', 'log_date'], 'vx_ws_time_logs_idx');
        });

        Schema::create('workspace_expense_claims', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->decimal('amount_usd', 12, 2);
            $table->string('category', 64);
            $table->string('description', 255);
            $table->string('receipt_ref', 190)->nullable();
            $table->string('status', 24)->default('pending'); // pending | approved | rejected
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'vx_ws_expenses_idx');
        });

        Schema::create('workspace_copilot_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('kind', 24); // transcript_summary | crm_autofill | proposal | workflow_draft
            $table->string('title', 190);
            $table->text('input_text');
            $table->text('output_text');
            $table->string('linked_type', 40)->nullable();
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'kind'], 'vx_ws_copilot_idx');
        });
    }

    public function down(): void
    {
        foreach ([
            'workspace_copilot_documents', 'workspace_expense_claims', 'workspace_time_logs',
            'workspace_drive_files', 'workspace_calendar_events', 'workspace_chat_messages',
            'workspace_chat_rooms', 'workspace_activity_feed', 'workspace_tasks',
            'workspace_sprints', 'workspace_projects', 'workspace_spa_entities',
            'workspace_spa_definitions', 'workspace_robot_runs', 'workspace_robots',
            'workspace_pipelines', 'workspace_contact_merges', 'workspace_omnichannel_messages',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
