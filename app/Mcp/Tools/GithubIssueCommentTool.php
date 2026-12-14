<?php

namespace App\Mcp\Tools;

use App\Mcp\ConfirmableMcpToolInterface;
use App\Services\Mcp\McpRequestContext;

/**
 * Post a comment on an issue or pull request — the pilot's one GitHub write.
 *
 * Restricted three ways: the repository must be a configured SANDBOX repository (an approved-for-reading repository
 * is not enough), the call is a two-step preview/confirm like every consequential tool, and the comment carries a
 * hidden marker derived from the idempotency key (or, without one, the confirmation token). Before posting, the
 * tool looks for that marker, so a repeat of a write whose reply was lost finds its own earlier comment instead of
 * adding a second.
 */
class GithubIssueCommentTool extends AbstractGithubTool implements ConfirmableMcpToolInterface
{
    private const MAX_PAGES = 5;

    public function name(): string
    {
        return 'github.issue.comment';
    }

    public function description(): string
    {
        return 'Comment on an issue or pull request in an approved SANDBOX GitHub repository. Previews first and posts '
            .'nothing; after explicit confirmation the comment is posted once (a repeat with the same idempotency key '
            .'returns the first comment). Refused for any repository that is not a sandbox repository.';
    }

    protected function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'repository' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 140, 'description' => 'owner/name of a sandbox repository'],
                'issue_number' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000],
            ],
            'required' => ['repository', 'issue_number', 'body'],
            'additionalProperties' => false,
        ];
    }

    protected function isReadOnly(): bool
    {
        return false;
    }

    protected function toolAnnotations(): array
    {
        return ['risk' => 'approval', 'required_permission' => 'github.comment', 'requires_confirmation' => true, 'sandbox_only' => true];
    }

    /** @return array{repository: string, issue_number: int, body: string} */
    private function validated(array $arguments): array
    {
        $repository = $this->policy->assertWritable((string) ($arguments['repository'] ?? ''));
        $number = (int) ($arguments['issue_number'] ?? 0);
        $body = trim((string) ($arguments['body'] ?? ''));

        $errors = [];
        if ($number < 1) {
            $errors['issue_number'] = ['issue_number must be a positive integer.'];
        }
        if ($body === '' || mb_strlen($body) > 4000) {
            $errors['body'] = ['body must be 1 to 4000 characters.'];
        }
        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }

        return ['repository' => $repository, 'issue_number' => $number, 'body' => $body];
    }

    public function execute(array $arguments, McpRequestContext $context): array
    {
        return $this->preview($arguments, $context);
    }

    public function preview(array $arguments, McpRequestContext $context): array
    {
        $this->authorize($context);
        $valid = $this->validated($arguments);

        return [
            'action' => 'Post a comment',
            'repository' => $valid['repository'],
            'issue_number' => $valid['issue_number'],
            'body' => $valid['body'],
            'sandbox' => true,
            'note' => 'Nothing has been posted. Confirm to post this comment once.',
        ];
    }

    public function executeConfirmed(array $arguments, McpRequestContext $context, array $confirmation): array
    {
        $this->authorize($context);
        // The previewed payload is what was approved, not whatever arrives with the confirming call.
        $valid = $this->validated($confirmation['arguments'] ?? $arguments);
        $key = (string) ($confirmation['idempotency_key'] ?? $confirmation['token'] ?? '');
        $marker = '<!-- lms-mcp:'.substr(hash('sha256', $valid['repository'].'#'.$valid['issue_number'].'|'.$key), 0, 32).' -->';

        $base = "repos/{$valid['repository']}/issues/{$valid['issue_number']}/comments";

        if ($key !== '') {
            $existing = $this->findMarked($base, $marker);
            if ($existing !== null) {
                return $this->result($valid, $existing, posted: false);
            }
        }

        $created = $this->guarded(fn () => $this->github->post($base, ['body' => $valid['body']."\n\n".$marker]));

        return $this->result($valid, $created, posted: true);
    }

    /** @return array<string, mixed>|null */
    private function findMarked(string $base, string $marker): ?array
    {
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $rows = $this->guarded(fn () => $this->github->get($base, ['per_page' => 100, 'page' => $page]));

            foreach ($rows as $comment) {
                if (is_array($comment) && str_contains((string) ($comment['body'] ?? ''), $marker)) {
                    return $comment;
                }
            }

            if (count($rows) < 100) {
                break;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function result(array $valid, array $comment, bool $posted): array
    {
        return [
            'repository' => $valid['repository'],
            'issue_number' => $valid['issue_number'],
            'comment_id' => $comment['id'] ?? null,
            'html_url' => $comment['html_url'] ?? null,
            'posted' => $posted,
            'already_posted' => ! $posted,
        ];
    }
}
