<?php

declare(strict_types=1);

namespace App\Module\Inbox\Mcp;

use App\Exception\DomainErrors;
use App\Module\Inbox\Command\AnswerInboxItemHandler;
use App\Module\Inbox\Command\AskInboxHandler;
use App\Module\Inbox\Command\DeclineInboxItemHandler;
use App\Module\Inbox\Command\JoinInboxAskHandler;
use App\Module\Inbox\Command\MarkInboxDecisionsAddressedHandler;
use App\Module\Inbox\Command\MarkInboxItemDoneHandler;
use App\Module\Inbox\Command\RunInboxActionHandler;
use App\Module\Inbox\Command\SearchInboxHandler;
use App\Module\Inbox\Command\WithdrawInboxItemHandler;
use App\Module\Inbox\Entity\InboxAction;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\InboxLimits;
use App\Module\Inbox\Service\InboxItemCloser;
use App\Module\Inbox\Service\InboxLinkResolver;
use App\Module\Inbox\Service\InboxSessionAsks;
use App\Module\Inbox\Service\RunCommandResolver;
use App\Module\Inbox\Service\RunSuggestions;
use App\Module\Inbox\Service\SessionPromptLimit;
use App\Module\Inbox\Service\SuggestedCommandCheck;
use App\Module\Workflow\Contract\AskLabelRule;
use Mcp\Exception\ToolCallException;

/**
 * Renders a handler's DomainErrors as the message an agent reads. An unmapped
 * key falls back to a generic message rather than leaking the key itself.
 */
final readonly class InboxToolErrorMessages
{
    public const string REVIEW_ON_PAGE = 'inbox.mcp.error.review_on_page';
    public const string UNMAPPED = 'The request was rejected. The error has been logged.';

    public function __construct(
        private SessionPromptLimit $promptLimit,
    ) {
    }

    public function forAgent(DomainErrors $errors): ToolCallException
    {
        $lines = [];
        foreach ($errors->errors as $argument => $key) {
            $lines[] = \sprintf('%s: %s', $argument, $this->sentence($key));
        }

        return new ToolCallException(implode("\n", $lines), previous: $errors);
    }

    public function sentence(string $key): string
    {
        return match ($key) {
            AskInboxHandler::ITEMS_EMPTY => 'Pass at least one item.',
            AskInboxHandler::TOO_MANY_ITEMS => \sprintf('Pass at most %d items in one call.', InboxLimits::MAX_ITEMS_PER_CALL),
            AskInboxHandler::TITLE_BLANK => 'An item title must not be blank.',
            AskInboxHandler::TITLE_TOO_LONG => \sprintf('An item title must be at most %d characters.', InboxItem::MAX_TITLE_LENGTH),
            AskInboxHandler::TITLE_MULTILINE => 'An item title must be one line. Put the detail in body.',
            AskInboxHandler::BODY_TOO_LONG => \sprintf('An item body must be at most %d characters.', InboxLimits::MAX_BODY_LENGTH),
            AskInboxHandler::OPTION_BLANK => 'An option must not be blank.',
            AskInboxHandler::OPTION_DUPLICATE => 'Each option must differ from the others.',
            AskInboxHandler::OPTION_TOO_LONG => \sprintf('An option must be at most %d characters.', InboxLimits::MAX_OPTION_LENGTH),
            AskInboxHandler::TOO_MANY_OPTIONS => \sprintf('A question takes at most %d options.', InboxLimits::MAX_OPTIONS),
            AskInboxHandler::TOO_MANY_LINKS => \sprintf('An item links at most %d cards and %d documents.', InboxLimits::MAX_LINKS, InboxLimits::MAX_LINKS),
            AskInboxHandler::TO_DO_WITH_ANSWER => 'A todo is marked done or declined, so it takes no options, multiple or freeText.',
            AskInboxHandler::NOTICE_WITH_ANSWER => 'A notice takes no answer, so it accepts no options, multiple or freeText.',
            AskInboxHandler::QUESTION_WITHOUT_ANSWER => 'A question needs options, freeText, or both, so the owner can answer it.',
            AskInboxHandler::MULTIPLE_WITHOUT_OPTIONS => 'multiple needs at least two options.',
            AskInboxHandler::RECOMMENDED_NEEDS_OPTIONS => 'recommendedOption needs options to point into.',
            AskInboxHandler::RECOMMENDED_OUT_OF_RANGE => 'recommendedOption must be an index into options, counting from 0.',
            AskInboxHandler::CONFIDENCE_INVALID => 'confidence must be high, moderate or low.',
            AskInboxHandler::CONFIDENCE_WITHOUT_RECOMMENDED => 'confidence needs a recommendedOption.',
            AskInboxHandler::RECOMMENDED_WITHOUT_CONFIDENCE => 'A recommendedOption needs a confidence: high, moderate or low.',
            AskInboxHandler::COSTS_NEED_OPTIONS => 'optionCosts needs options to describe.',
            AskInboxHandler::COSTS_COUNT => 'optionCosts needs one line for each option, in the order of options. Use an empty string for an option with no cost.',
            AskInboxHandler::COST_TOO_LONG => \sprintf('A cost line must be at most %d characters.', InboxLimits::MAX_OPTION_COST_LENGTH),
            AskInboxHandler::TOO_MANY_DETAILS => \sprintf('An item takes at most %d detail fields.', InboxLimits::MAX_DETAILS),
            AskInboxHandler::DETAIL_NAME_INVALID => 'A detail field name must be one non-blank line, and each name must differ from the others.',
            AskInboxHandler::DETAIL_NAME_TOO_LONG => \sprintf('A detail field name must be at most %d characters.', InboxLimits::MAX_DETAIL_NAME_LENGTH),
            AskInboxHandler::DETAIL_BLANK => 'A detail field must not be blank.',
            AskInboxHandler::DETAIL_TOO_LONG => \sprintf('A detail field must be at most %d characters.', InboxLimits::MAX_DETAIL_LENGTH),
            AskInboxHandler::LABEL_INVALID => \sprintf('A label must be lowercase words joined by hyphens, at most %d characters, such as "naming".', AskLabelRule::MAX_NAME_LENGTH),
            AskInboxHandler::LABEL_NEEDS_QUESTION => 'A label belongs on a question with options. A todo, a review and a question with only freeText take none.',
            AskInboxHandler::LABEL_NEEDS_BLOCKING => 'A labelled ask blocks. Leave out blocking, or pass true.',
            AskInboxHandler::LABEL_NO_MULTIPLE => 'A labelled ask takes one answer, so it accepts no multiple.',
            AskInboxHandler::LABEL_LOG_NEEDS_CARD => 'A logged ask needs a card. Pass cardIds with the card it is about, or ask from a card run.',
            AskInboxHandler::LABEL_NEEDS_RECOMMENDED => 'A labelled ask needs a recommendedOption with a confidence, because Loupe may answer it with that option.',
            AskInboxHandler::LABEL_FIELD_MISSING => 'A labelled ask must carry this detail field. Write the facts behind your choice under it.',
            AskInboxHandler::SUGGESTION_UNKNOWN_ACTION => \sprintf('A suggested action must be one of: %s. inbox_actions lists them.', implode(', ', RunSuggestions::ACTIONS)),
            AskInboxHandler::SUGGESTION_DUPLICATE => 'Suggest each action once.',
            AskInboxHandler::SUGGESTION_TWO_RECOMMENDED => 'Mark at most one suggested action as recommended.',
            AskInboxHandler::SUGGESTION_REASON_BLANK => 'A suggested action needs a reason the owner reads.',
            AskInboxHandler::SUGGESTION_REASON_TOO_LONG => \sprintf('A suggestion reason must be at most %d characters.', RunSuggestions::MAX_REASON_LENGTH),
            AskInboxHandler::SUGGESTION_CARD_NOT_LINKED => 'The cardId of a suggested action must be one of the cardIds of the same item.',
            AskInboxHandler::TOO_MANY_SUGGESTIONS => \sprintf('Suggest at most %d actions on one item.', RunSuggestions::MAX_SUGGESTIONS),
            AskInboxHandler::SUGGESTION_RUN_COMMAND_KIND => 'Only a todo can suggest run-command. A question and a review cannot.',
            AskInboxHandler::SUGGESTION_COMMAND_REQUIRED => 'A run-command suggestion needs a command with the name of the entry.',
            AskInboxHandler::SUGGESTION_COMMAND_UNEXPECTED => 'Only a run-command suggestion takes command and proposedEntry.',
            AskInboxHandler::SUGGESTION_BRANCH_INVALID => \sprintf('The branch of a command must be a git branch name of at most %d characters.', SuggestedCommandCheck::MAX_BRANCH_LENGTH),
            AskInboxHandler::SUGGESTION_PARAM_INVALID => 'The params of a command must name each param of the entry once, and each value must match the pattern of its param whole.',
            AskInboxHandler::SUGGESTION_ENTRY_INVALID => \sprintf('proposedEntry must be YAML of at most %d characters: a mapping with action: command, and params that each have a pattern.', RunSuggestions::MAX_PROPOSED_ENTRY_LENGTH),
            AskInboxHandler::SUGGESTION_PROMPT_UNEXPECTED => 'Only a start-session suggestion takes a prompt.',
            AskInboxHandler::SUGGESTION_PROMPT_TOO_LONG => \sprintf('A suggestion prompt must be at most %d characters on this instance.', $this->promptLimit->maxLength()),
            AskInboxHandler::SUGGESTION_PROMPT_BLANK => 'A suggestion prompt must not be blank. Leave it out, or write the instruction the session starts with.',
            InboxLinkResolver::CARD_UNKNOWN => 'Every card id must name a card of this project.',
            InboxLinkResolver::DOCUMENT_UNKNOWN => 'Every document id must name a document of this project.',
            InboxLinkResolver::PULL_REQUEST_UNKNOWN => 'The pull request id must name a pull request linked to a card in this project.',
            AskInboxHandler::REVIEW_TARGET_REQUIRED => 'A review requires exactly one reviewDocumentId or reviewPullRequestId.',
            AskInboxHandler::REVIEW_TARGET_WRONG_KIND => 'Only a review item can have a review target.',
            AskInboxHandler::REVIEW_WITH_ANSWER => 'A review takes Approve or Request changes, so it accepts no options, multiple or freeText.',
            InboxSessionAsks::SESSION_ASK_ELSEWHERE => 'This session already has an open ask in another project. Ask there, or wait until that ask closes.',
            InboxSessionAsks::BRIDGE_MISMATCH => 'This session\'s open ask already names another bridge. Pass the same bridgeId, or none.',
            InboxSessionAsks::CONTEXT_TOO_LONG => \sprintf('The context of an ask must be at most %d characters, counting the context earlier calls added.', InboxLimits::MAX_CONTEXT_LENGTH),
            InboxItemCloser::ITEM_NOT_OPEN => 'The item is already closed. Read its answer with inbox_get.',
            WithdrawInboxItemHandler::REASON_BLANK => 'Pass the reason you no longer need the item.',
            WithdrawInboxItemHandler::REASON_TOO_LONG => \sprintf('A withdraw reason must be at most %d characters.', InboxLimits::MAX_WITHDRAW_REASON_LENGTH),
            WithdrawInboxItemHandler::REPORT_REVIEW_NOT_WITHDRAWABLE => 'Loupe opened this item for a discovery report that waits for review, so no agent can withdraw it. It closes with the verdict, or when a newer run replaces the report.',
            WithdrawInboxItemHandler::WAIT_NOT_WITHDRAWABLE => 'Loupe opened this item for a card that waits for a person, so no agent can withdraw it. It closes when the card no longer waits.',
            WithdrawInboxItemHandler::NOTICE_NOT_WITHDRAWABLE => 'Loupe opened this notice for a fact about the project, so no agent can withdraw it. It closes when the fact ends.',
            WithdrawInboxItemHandler::WORKFLOW_NOT_WITHDRAWABLE => 'A rule asked this workflow question, so no agent can withdraw it. It closes when the rule no longer asks.',
            WithdrawInboxItemHandler::NOT_ASKING_SESSION => 'Only the session that asked first can withdraw this item. Pass your own session id.',
            JoinInboxAskHandler::NOT_AGENT_ITEM => 'Loupe opened this item for a card wait, a fact or a rule, so no agent can join it. Only an item that an agent or a person asked is joinable.',
            MarkInboxDecisionsAddressedHandler::NO_CHANGE => 'The owner changed none of these decisions, or one of the ids names a decision with no change.',
            MarkInboxDecisionsAddressedHandler::NOT_FOUND => 'A decision id names no decision of this project. Pass the ids that decision_list gave you.',
            MarkInboxDecisionsAddressedHandler::STALE => 'The owner changed a decision again after you read it. Nothing is marked. Call decision_list again and act on the new change.',
            MarkInboxDecisionsAddressedHandler::OTHER_CARD => 'A decision belongs to another card than the card of your run. Mark only the decisions of your own card.',
            CallerSessionGuard::NOT_CALLER => 'Pass your own session id. This call comes from another session.',
            SearchInboxHandler::QUERY_BLANK => 'Pass a query to search for. To read the inbox page by page instead, call inbox_list.',
            AnswerInboxItemHandler::NOT_A_QUESTION => 'Only a question takes an answer.',
            AnswerInboxItemHandler::UNKNOWN_OPTION => 'Each selected option must be an index into the options of the item, counting from 0.',
            AnswerInboxItemHandler::ONE_OPTION => 'This question takes one option.',
            AnswerInboxItemHandler::NO_FREE_TEXT => 'This question takes no free text. Pass selectedOptions alone.',
            AnswerInboxItemHandler::EMPTY => 'Pass at least one selected option or a note.',
            MarkInboxItemDoneHandler::NOT_A_TO_DO => 'Only a todo can be marked done.',
            DeclineInboxItemHandler::WORKFLOW_NOT_DECLINABLE => 'A workflow question cannot be declined. Answer it with inbox_action_run.',
            InboxItemCloser::ERROR_FINAL => 'The item is closed, so its response is final.',
            RunInboxActionHandler::NOT_AVAILABLE => 'This action does not fit the item now. The item may be closed, or the state it waits on changed. Read the item with inbox_get.',
            RunInboxActionHandler::NOTE_TOO_LONG => \sprintf('A note must be at most %d characters.', InboxAction::MAX_NOTE_LENGTH),
            RunInboxActionHandler::SESSION_PROMPT_TOO_LONG => \sprintf('A session prompt must be at most %d characters on this instance.', $this->promptLimit->maxLength()),
            RunInboxActionHandler::COMMAND_LIVE => 'This command is already queued or running for this item.',
            RunInboxActionHandler::COMMAND_CHANGED => 'The command changed on the bridge, or the digest is not the one of the last preview. Call again without runDigest, show the new preview to the owner, then call with the new digest.',
            RunInboxActionHandler::ENTRIES_CHANGED => 'The waiting change of the repository entries was updated. Read it on the inbox page, then confirm it.',
            RunCommandResolver::RUNNING => 'This command is queued or running.',
            RunCommandResolver::NO_BRIDGE => 'No bridge that follows this project asked for this command.',
            RunCommandResolver::UNSUPPORTED => 'The bridge cannot run commands from the inbox. The owner must update the CLI.',
            RunCommandResolver::ENTRY_MISSING => 'The rule file of the bridge has no such command.',
            RunCommandResolver::ENTRY_REPLACED => 'The rule file of the bridge has its own entry of this name for this project, and the bridge reports no command for it.',
            RunCommandResolver::ENTRY_EXISTS => 'The bridge refused to add this command, because its rule file held another entry of this name. It reports no command of that name for this project. The owner must change that entry in the rule file by hand, then run loupe bridge reload.',
            RunCommandResolver::PARAM_INVALID => 'A param value does not fit the pattern of its param.',
            RunCommandResolver::NO_WORKTREE => 'The bridge has no worktree for this branch.',
            RunCommandResolver::PLACEHOLDER_MISSING => 'The command needs a card, and this item has no single card.',
            RunCommandResolver::PLACEHOLDER_UNKNOWN => 'The command uses a value that the bridge fills only at the run, so Loupe cannot show the command before it runs.',
            self::REVIEW_ON_PAGE => 'A review verdict stays on the inbox page. Ask the owner to give it there, or call document_verdict_submit when the owner gave it in the chat.',
            default => self::UNMAPPED,
        };
    }
}
