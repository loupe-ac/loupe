<?php

declare(strict_types=1);

namespace App\Module\Review\Mcp;

use App\Exception\DomainErrors;
use App\Module\Review\Command\ReplyToCommentHandler;
use App\Module\Review\Entity\DecisionAnswer;
use App\Module\Review\Entity\Document;
use App\Module\Review\Entity\Series;
use App\Module\Review\Entity\Tag;
use App\Module\Workflow\Contract\DocumentWriteGuard;
use Mcp\Exception\ToolCallException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Renders a handler's DomainErrors as the message an agent reads.
 *
 * DomainErrors carries translation keys, which are meaningless to a caller that
 * has no locale and no UI. An unmapped key falls back to a generic message
 * rather than leaking the key itself, so adding a new domain failure can never
 * put `review.foo.error.bar` in front of an agent.
 *
 * ToolCallErrorMessagesTest reads every literal key the Review module throws
 * and fails when one has no sentence here, so the fallback stays a safety net
 * rather than the normal path.
 */
final readonly class ToolCallErrorMessages
{
    public const string UNMAPPED = 'The request was rejected. The error has been logged.';

    public const string GUARD_REFUSED = 'A rule of another part of the app refused this.';

    /** The English message of the key of a guard. A key with no message gives a fixed sentence. */
    public static function guardSentence(TranslatorInterface $translator, string $key): string
    {
        $sentence = $translator->trans($key, locale: 'en');

        return $sentence === $key ? self::GUARD_REFUSED : $sentence;
    }

    public function forAgent(DomainErrors $errors): ToolCallException
    {
        $lines = [];
        foreach ($errors->errors as $argument => $key) {
            $lines[] = \sprintf('%s: %s', $argument, self::sentence($key, $errors->parameters[$argument] ?? []));
        }

        return new ToolCallException(implode("\n", $lines), previous: $errors);
    }

    /**
     * The same shape for a rule a tool enforces at its own boundary, so an
     * agent reads one format whichever layer rejected the call.
     */
    public function forArgument(string $argument, string $message): ToolCallException
    {
        return new ToolCallException(\sprintf('%s: %s', $argument, $message));
    }

    /**
     * @param array<string, int|string> $parameters
     */
    public static function sentence(string $key, array $parameters = []): string
    {
        return match ($key) {
            'review.create.error.blank', 'review.rename.error.blank' => 'A document title must not be blank.',
            'review.create.error.too_long', 'review.rename.error.too_long' => \sprintf('A document title must be at most %d characters.', Document::MAX_TITLE_LENGTH),
            Document::MARKDOWN_TOO_LARGE => 'The markdown content exceeds the maximum allowed size.',
            'review.revise.error.description_blank' => 'A description of what changed in this version is required.',
            'review.archive.error.reason_blank' => 'A reason for archiving the document is required.',
            'review.publish.error.archived' => 'An archived document cannot be published. Restore it with document_unarchive first.',
            'review.tags.error.too_long' => \sprintf('A tag name must be at most %d characters.', Tag::MAX_NAME_LENGTH),
            'review.series.error.name_required' => 'A series ordinal needs a series name beside it.',
            'review.series.error.too_long' => \sprintf('A series name must be at most %d characters.', Series::MAX_NAME_LENGTH),
            'review.series.error.ordinal_required' => 'A series name needs an ordinal beside it, counting from 1.',
            'review.series.error.ordinal_not_positive' => 'A series ordinal must be 1 or greater.',
            'review.series.error.ordinal_too_large' => \sprintf('A series ordinal must be at most %d.', Series::MAX_ORDINAL),
            'review.series.error.ordinal_taken' => 'Another document in that series already holds that ordinal.',
            'review.series.error.name_taken' => 'The project already has a series of that name.',
            'review.references.error.self_reference' => 'A document cannot reference itself.',
            'review.references.error.other_project' => 'A document can only reference documents in the same project.',
            'review.document.comment.error.stale_version' => 'The document changed since you read it. Read it again, then submit your annotation.',
            'review.decision.error.unknown_version' => 'The document has no version with that number.',
            'review.decision.error.unknown' => 'This version of the document holds no decision with that id.',
            'review.decision.error.unknown_option' => 'That decision offers no option with that index.',
            'review.decision.error.stale_version' => 'The document has a newer version. Read it again before you answer a decision.',
            'review.form.save_decision_answer_form.note.too_long' => \sprintf('A decision note must be at most %d characters.', DecisionAnswer::MAX_NOTE_LENGTH),
            'review.document.suggestion.error.no_anchor' => 'A suggestion must quote the text that it replaces.',
            'review.document.flash.verdict_none' => 'You left no verdict on this document, so there is none to withdraw.',
            'review.document.flash.verdict_already_withdrawn' => 'You already withdrew your verdict on this document.',
            'review.document.flash.verdict_invalid' => 'That verdict is not one this document accepts.',
            'review.document.flash.verdict_stale' => 'The document has a newer version. Review it before you submit a verdict.',
            'review.document.flash.verdict_changed' => 'The review changed since you read it. Call document_get_review again and show the owner the newer verdict. Then call again with its verdictId.',
            'review.document.flash.decisions_unanswered' => self::unansweredSentence((int) ($parameters['%count%'] ?? 0)),
            'review.document.flash.note_required' => 'Explain the changes you request in a review note.',
            'review.document.flash.note_or_comment_required' => 'Write a review note, or leave a comment on the passage to change.',
            'review.revise.error.stale_version' => 'The document has a newer version. Compare it with your draft before you save a revision.',
            DocumentWriteGuard::OTHER_DOCUMENT => 'This run revises one document, and it may change no other.',
            DocumentWriteGuard::RUN_UNVERIFIED => 'Loupe cannot check this run now, so it wrote nothing. Make the same call again.',
            DocumentWriteGuard::RUN_STOPPED => 'This run was stopped, so it may change the document no more. End the run.',
            'comment.error.not_owner' => 'You can only comment on your own documents.',
            'comment.error.not_found' => 'This thread no longer exists. Read the document review again.',
            'comment.error.deleted' => 'This thread is deleted. The owner must restore it before you can make changes.',
            'comment.error.thread_required' => 'Use the top-level comment of the thread instead of a reply.',
            'comment.error.stale_deletion' => 'The deletion state has changed. Read the deleted thread again before retrying.',
            'comment.error.reply_empty' => 'A reply must not be blank.',
            'comment.error.reply_too_long' => \sprintf('A reply must be at most %d bytes.', ReplyToCommentHandler::MAX_BODY_BYTES),
            'comment.error.reply_to_reply' => 'A reply can only be added to the top-level comment of a thread.',
            'comment.error.resolve_reply' => 'Only the top-level comment of a thread can be resolved.',
            'comment.error.reopen_reply' => 'Only the top-level comment of a thread can be reopened.',
            'comment.error.reopen_not_resolved' => 'That comment is not resolved, so it cannot be reopened.',
            default => self::UNMAPPED,
        };
    }

    private static function unansweredSentence(int $count): string
    {
        return 1 === $count
            ? '1 decision has no answer yet. Answer it with document_decision_answer first, or request changes.'
            : \sprintf('%d decisions have no answer yet. Answer them with document_decision_answer first, or request changes.', $count);
    }
}
