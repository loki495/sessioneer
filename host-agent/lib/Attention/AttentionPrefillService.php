<?php
declare(strict_types=1);

namespace HostAgent\Attention;

use HostAgent\Launch\AdoptService;
use HostAgent\Launch\ResumePacketService;

/**
 * The Attention page's "Continue in form" and "New manager" buttons: the prompt and Dibs task the New Session form is
 * prefilled with. Read-only; nothing is launched, so Andres still sees and can change the folder, profile and prompt.
 *
 * continue: the resume packet of the plan's next ready step, bound to that step. manager: the `--adopt` dry-run
 * prompt, bound to the plan. When Dibs cannot give that prompt, a short one naming the plan stands in and `note`
 * says why, so the button still opens a useful form.
 */
final class AttentionPrefillService
{
    private const READ_BUDGET_SECONDS = 20;
    private const READ_TIMEOUT_SECONDS = 3;
    private const MODES = ['continue', 'manager'];

    /**
     * @param array<string, mixed> $request plan_id (Dibs id) and mode (continue or manager)
     * @param array<string, mixed> $deps read(int): ?array, packet(array): array and adopt(array): array, for tests
     * @return array<string, mixed> ok, mode, prompt, task_id, workdir (null when unknown) and note (null when the full
     *                              prompt was built), or ok:false with message for a bad request
     */
    public static function prefill(array $request, array $deps = []): array
    {
        $id = $request['plan_id'] ?? null;
        if ((!is_string($id) && !is_int($id)) || preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$id) !== 1) {
            return ['ok' => false, 'message' => 'plan_id must be a Dibs id, digits only'];
        }
        $mode = $request['mode'] ?? null;
        if (!in_array($mode, self::MODES, true)) {
            return ['ok' => false, 'message' => 'mode must be continue or manager'];
        }
        $id = (int)$id;
        return $mode === 'manager' ? self::manager($id, $deps) : self::continue_step($id, $deps);
    }

    /** @param array<string, mixed> $deps
     * @return array<string, mixed>
     */
    private static function manager(int $id, array $deps): array
    {
        $adopt = $deps['adopt'] ?? static fn (array $r): array => AdoptService::adopt($r);
        $reply = $adopt(['plan_id' => (string)$id, 'dry_run' => true]);
        if (($reply['ok'] ?? false) === true && is_string($reply['prompt'] ?? null) && $reply['prompt'] !== '') {
            return self::reply('manager', $reply['prompt'], $id, null, null);
        }
        $prompt = "Act as the manager of plan {$id} (skill orchestrator-worker): read the plan and its steps with todo_show, "
            . 'hand each open step to a worker with `sessioneer --task <step>`, and write no code beyond small edits.';
        return self::reply('manager', $prompt, $id, null, self::why($reply, 'The manager board could not be built'));
    }

    /** @param array<string, mixed> $deps
     * @return array<string, mixed>
     */
    private static function continue_step(int $id, array $deps): array
    {
        $deadline = microtime(true) + self::READ_BUDGET_SECONDS;
        $read = $deps['read'] ?? static fn (int $n): ?array => ResumePacketService::read_document($n, self::READ_TIMEOUT_SECONDS);
        $fallback = "Continue plan {$id}: read it and its newest handoff with todo_show, then take its next open step.";
        $plan = $read($id);
        if (!is_array($plan) || ($plan['withheld'] ?? false) || ($plan['id'] ?? null) !== $id) {
            return self::reply('continue', $fallback, $id, null, "Plan {$id} could not be read from Dibs");
        }
        if (($plan['state'] ?? null) !== 'OPEN') {
            return ['ok' => false, 'message' => "Plan {$id} is not open"];
        }
        $step = AttentionContinueService::ready_step($plan, $read, $deadline);
        if (!is_array($step)) {
            $note = $step === 'timeout' ? 'Dibs took too long to read' : "Plan {$id} has no open step that is ready to start";
            return self::reply('continue', $fallback, $id, null, $note);
        }
        $stepId = (int)$step['id'];
        $workdir = AttentionContinueService::known_workdir($plan, $step);
        $packet = $deps['packet'] ?? static fn (array $r): array => ResumePacketService::packet($r, self::READ_TIMEOUT_SECONDS);
        $reply = $packet(['step_id' => (string)$stepId]);
        if (($reply['ok'] ?? false) === true && is_string($reply['packet'] ?? null) && $reply['packet'] !== '') {
            return self::reply('continue', $reply['packet'], $stepId, $workdir, null);
        }
        $prompt = "Continue plan {$id} at step {$stepId}: read the step and its latest checkpoint with todo_show, then carry on.";
        return self::reply('continue', $prompt, $stepId, $workdir, self::why($reply, 'The resume packet could not be built'));
    }

    /** @return array<string, mixed> */
    private static function reply(string $mode, string $prompt, int $task, ?string $workdir, ?string $note): array
    {
        return ['ok' => true, 'mode' => $mode, 'prompt' => $prompt, 'task_id' => $task, 'workdir' => $workdir, 'note' => $note];
    }

    /** @param array<string, mixed> $reply */
    private static function why(array $reply, string $default): string
    {
        $message = $reply['message'] ?? null;
        // The page has no force option, so the CLI's advice to use one is dropped.
        $message = is_string($message) ? trim(str_replace('. Use --force to adopt it anyway', '', $message)) : '';
        return $message !== '' ? $message : $default;
    }
}
