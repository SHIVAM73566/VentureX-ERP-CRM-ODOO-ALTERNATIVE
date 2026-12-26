<?php

namespace App\Http\Controllers\Workspace;

use App\Http\Controllers\Controller;
use App\Models\Workspace\ActivityFeedItem;
use App\Models\Workspace\ChatRoom;
use App\Models\Workspace\CopilotDocument;
use App\Models\Workspace\OmnichannelMessage;
use App\Models\Workspace\SpaDefinition;
use App\Models\Workspace\SpaEntity;
use App\Models\Workspace\TimeLog;
use App\Models\Workspace\WorkspacePipeline;
use App\Models\Workspace\WorkspaceRobot;
use App\Models\Workspace\WorkspaceRobotRun;
use App\Models\Workspace\WorkspaceTask;
use App\Services\Workspace\WorkspaceSuiteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WorkspaceController extends Controller
{
    public function __construct(private readonly WorkspaceSuiteService $workspace) {}

    public function index(Request $request): View
    {
        $view = $request->string('view', 'list')->toString();

        return view('workspace.index', [
            'activeView' => in_array($view, ['list', 'kanban', 'gantt', 'scrum', 'workload'], true) ? $view : 'list',
            'taskBoard' => $this->workspace->tasksForView($view),
            'messages' => OmnichannelMessage::ofCompany()->latest()->limit(10)->get(),
            'pipelines' => WorkspacePipeline::ofCompany()->latest()->get(),
            'robots' => WorkspaceRobot::ofCompany()->latest()->limit(20)->get(),
            'robotRuns' => WorkspaceRobotRun::ofCompany()->latest()->limit(10)->get(),
            'spaDefinitions' => SpaDefinition::ofCompany()->orderBy('id')->get(),
            'spaEntities' => SpaEntity::ofCompany()->latest()->limit(20)->get(),
            'feed' => ActivityFeedItem::ofCompany()->latest()->limit(15)->get(),
            'chatRooms' => ChatRoom::ofCompany()->latest()->limit(10)->get(),
            'timeLogs' => TimeLog::ofCompany()->latest()->limit(10)->get(),
            'orgChart' => $this->workspace->orgChart(),
            'copilotDocs' => CopilotDocument::ofCompany()->latest()->limit(10)->get(),
            'timeReport' => $this->workspace->timeReport('daily'),
            'taskCount' => WorkspaceTask::ofCompany()->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $action = (string) $request->input('action', '');
        $data = $request->except(['_token', '_method', 'action']);

        switch ($action) {
            case 'seed_spa':
                $this->workspace->seedDefaultSpaDefinitions();
                $message = 'Vendor Onboarding, Warranty Claims and Customs Clearance pipelines ready.';
                break;
            case 'ingest_message':
                $result = $this->workspace->ingestMessage($data);
                $message = 'Channel message recorded ('.count($result['duplicate_suggestions']).' duplicate suggestion(s)).';
                break;
            case 'merge_duplicate':
                $this->workspace->mergeDuplicate($data);
                $message = 'Duplicate relationship logged without deleting any record.';
                break;
            case 'create_pipeline':
                $data['stages'] = array_values(array_filter(explode(',', (string) ($data['stages'] ?? '')), 'trim'));
                $this->workspace->createPipeline($data);
                $message = 'Multi-pipeline Kanban created.';
                break;
            case 'create_robot':
                $data['actions'] = array_values(array_filter(array_map('trim', explode(',', (string) ($data['actions'] ?? '')))));
                $this->workspace->createRobot($data);
                $message = 'No-code IFTTT robot saved.';
                break;
            case 'fire_robot':
                $runs = $this->workspace->fireEvent(
                    (string) ($data['trigger_event'] ?? 'deal_stage_changed'),
                    (string) ($data['trigger_stage'] ?? 'qualified'),
                    ['type' => 'deal', 'id' => (int) ($data['subject_id'] ?? 0), 'label' => (string) ($data['label'] ?? 'Deal')]
                );
                $message = count($runs).' robot run(s) completed.';
                break;
            case 'create_spa_definition':
                $data['stages'] = array_values(array_filter(explode(',', (string) ($data['stages'] ?? '')), 'trim'));
                $data['form_fields'] = array_values(array_filter(explode(',', (string) ($data['form_fields'] ?? '')), 'trim'));
                $this->workspace->createSpaDefinition($data);
                $message = 'Custom SPA pipeline created.';
                break;
            case 'create_spa_entity':
                $this->workspace->createSpaEntity($data);
                $message = 'SPA entity created.';
                break;
            case 'advance_spa_entity':
                $this->workspace->advanceSpaEntity(
                    SpaEntity::ofCompany()->findOrFail((int) ($data['entity_id'] ?? 0)),
                    (string) ($data['stage'] ?? '')
                );
                $message = 'SPA entity moved to next stage.';
                break;
            case 'create_project':
                $this->workspace->createProject($data);
                $message = 'Project created.';
                break;
            case 'create_sprint':
                $this->workspace->createSprint($data);
                $message = 'Sprint created.';
                break;
            case 'create_task':
                $this->workspace->createTask($data);
                $message = 'Task created and linked across all 5 views.';
                break;
            case 'post_feed':
                $data['options'] = array_values(array_filter(explode(',', (string) ($data['options'] ?? '')), 'trim'));
                $this->workspace->postFeed($data);
                $message = 'Activity feed item published.';
                break;
            case 'vote_poll':
                $this->workspace->votePoll(
                    ActivityFeedItem::ofCompany()->findOrFail((int) ($data['poll_id'] ?? 0)),
                    (string) ($data['option'] ?? '')
                );
                $message = 'Poll vote recorded.';
                break;
            case 'create_chat_room':
                $data['participant_ids'] = array_values(array_filter(explode(',', (string) ($data['participant_ids'] ?? '')), 'is_numeric'));
                $this->workspace->createChatRoom($data);
                $message = 'Chat room created with WebRTC audio/video available.';
                break;
            case 'post_chat':
                $this->workspace->postChatMessage(
                    ChatRoom::ofCompany()->findOrFail((int) ($data['room_id'] ?? 0)),
                    (string) ($data['body'] ?? '')
                );
                $message = 'Chat message posted.';
                break;
            case 'calendar_event':
                $this->workspace->scheduleCalendarEvent($data);
                $message = 'Shared calendar event scheduled.';
                break;
            case 'upload_drive_file':
                $this->workspace->uploadDriveFile($data);
                $message = 'Versioned document saved in Company Drive.';
                break;
            case 'clock_in':
                $this->workspace->clockIn($data);
                $message = 'Clock-in recorded.';
                break;
            case 'clock_out':
                $this->workspace->clockOut(TimeLog::ofCompany()->findOrFail((int) ($data['time_log_id'] ?? 0)));
                $message = 'Clock-out recorded and minutes calculated.';
                break;
            case 'log_task_time':
                $this->workspace->logTaskTime($data);
                $message = 'Task time log recorded.';
                break;
            case 'submit_expense':
                $this->workspace->submitExpenseClaim($data);
                $message = 'Expense claim submitted for approval.';
                break;
            case 'summarize_transcript':
                $this->workspace->summarizeTranscript((string) ($data['transcript'] ?? ''));
                $message = 'AI CoPilot call summary saved.';
                break;
            case 'autofill_crm':
                $this->workspace->autoFillCrm((string) ($data['text'] ?? ''));
                $message = 'AI CoPilot CRM auto-fill draft saved.';
                break;
            case 'draft_proposal':
                $this->workspace->draftProposal($data);
                $message = 'AI CoPilot sales proposal drafted.';
                break;
            case 'draft_workflow':
                $this->workspace->draftWorkflowRule((string) ($data['plain_text'] ?? ''));
                $message = 'Plain text converted into an IFTTT robot rule.';
                break;
            default:
                throw ValidationException::withMessages(['action' => 'Unknown workspace action.']);
        }

        return redirect()->route('workspace.index')->with('success', $message);
    }
}
