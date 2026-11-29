<?php

declare(strict_types=1);

namespace App\Module\Inbox\Controller;

use App\Controller\AppController;
use App\Exception\DomainErrors;
use App\Module\Account\Entity\User;
use App\Module\Board\Entity\Card;
use App\Module\Inbox\Command\RunInboxActionCommand;
use App\Module\Inbox\Command\RunInboxActionHandler;
use App\Module\Inbox\Entity\InboxActionKind;
use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemCard;
use App\Module\Inbox\Form\RunInboxActionFormType;
use App\Module\Inbox\Form\RunInboxActionRequest;
use App\Module\Inbox\Security\InboxItemVoter;
use App\Module\Inbox\Service\InboxActionFeedback;
use App\Module\Inbox\Service\InboxAvailability;
use App\Module\Inbox\Service\InboxReturnTargetResolver;
use App\Module\Inbox\View\InboxActionVerb;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\EnumRequirement;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Runs one action or one response of the owner on an item. Every kind needs the right to answer the item.
 * A verdict on a document also needs the right to contribute to that document.
 */
#[IsGranted(InboxItemVoter::ANSWER, subject: 'item')]
#[IsGranted(new Expression('subject["kind"].value != "submit-review" or is_granted("inbox_item.review_document", subject["item"])'), subject: ['item', 'kind'])]
#[Route(
    '/projects/{projectId}/inbox/items/{itemId}/actions/{kind}',
    name: 'app_inbox_item_action',
    requirements: [
        'itemId' => Requirement::UUID,
        'kind' => new EnumRequirement([InboxActionKind::ResumeRun, InboxActionKind::RetryCard, InboxActionKind::HoldCard, InboxActionKind::SendAgent, InboxActionKind::StartSession, InboxActionKind::RunCommand, InboxActionKind::AddEntry, InboxActionKind::ConfirmEntries, InboxActionKind::Dismiss, InboxActionKind::Answer, InboxActionKind::Complete, InboxActionKind::SubmitReview]),
    ],
    methods: ['POST'],
)]
final class RunInboxActionController extends AppController
{
    public function __construct(
        private readonly RunInboxActionHandler $runAction,
        private readonly FormFactoryInterface $formFactory,
        private readonly InboxAvailability $inbox,
        private readonly InboxReturnTargetResolver $returnTargets,
        private readonly InboxActionFeedback $feedback,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(
        Request $request,
        InboxActionKind $kind,
        #[MapEntity(expr: 'repository.findOneByIdAndProjectId(itemId, projectId)')] InboxItem $item,
    ): Response {
        $this->inbox->requireEnabled();
        $return = $this->returnTargets->resolve($request, $item);
        $user = $this->getUser() instanceof User ? $this->getUser() : throw new \LogicException('The route needs a signed-in user.');

        // The reply card of a thread and the response form of the item post to this address, each under its own name.
        $data = new RunInboxActionRequest();
        $form = $this->formFactory->createNamed(RunInboxActionFormType::responseNameFor($item), RunInboxActionFormType::class, $data);
        $form->handleRequest($request);
        if (!$form->isSubmitted()) {
            $data = new RunInboxActionRequest();
            $form = $this->formFactory->createNamed(RunInboxActionFormType::nameFor($item), RunInboxActionFormType::class, $data);
            $form->handleRequest($request);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                ($this->runAction)(new RunInboxActionCommand(
                    item: $item,
                    kind: $kind,
                    note: $data->note ?? '',
                    user: $user,
                    branch: '' === ($data->branch ?? '') ? null : $data->branch,
                    params: [] === $data->params ? null : $data->params,
                    runDigest: $data->runDigest,
                    entriesDigest: $data->entriesDigest,
                    sessionPrompt: $data->sessionPrompt,
                    selectedOptions: $data->selectedOptions ?? '',
                    verdict: $data->verdict,
                    versionNumber: $data->versionNumber,
                    expectedReviewId: $data->expectedReviewId,
                    expectedUrl: $data->expectedUrl,
                ));
                // Read again, because a saved response can move the item to the completed queue.
                $saved = $this->returnTargets->resolve($request, $item, $return);
                $verb = match ($kind) {
                    InboxActionKind::ResumeRun => InboxActionVerb::Resumed,
                    InboxActionKind::RetryCard => InboxActionVerb::Retried,
                    InboxActionKind::HoldCard => InboxActionVerb::Held,
                    InboxActionKind::SendAgent => InboxActionVerb::AgentSent,
                    InboxActionKind::StartSession => InboxActionVerb::SessionStarted,
                    InboxActionKind::RunCommand => InboxActionVerb::CommandQueued,
                    InboxActionKind::AddEntry => InboxActionVerb::EntryQueued,
                    InboxActionKind::ConfirmEntries => InboxActionVerb::ConfirmQueued,
                    InboxActionKind::Answer => InboxActionVerb::Answered,
                    InboxActionKind::Complete => InboxActionVerb::Done,
                    InboxActionKind::SubmitReview => InboxActionVerb::Reviewed,
                    default => InboxActionVerb::Declined,
                };

                $card = 'app_board_card' === $saved->route ? $this->linkedCard($item, (string) ($saved->routeParameters['cardId'] ?? '')) : null;
                if (null !== $card && 'card-drawer-frame' === $request->headers->get('Turbo-Frame') && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                    return new Response(
                        $this->renderView('@Inbox/_linked_inbox_section.stream.html.twig', ['card' => $card]).$this->renderView('_flash.stream.html.twig', ['severity' => 'success', 'message' => $this->feedback->message($item, $verb)]),
                        Response::HTTP_OK,
                        ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
                    );
                }

                $this->feedback->saved($saved, $item, $verb);

                return $this->redirectToRoute($saved->route, $saved->routeParameters);
            } catch (DomainErrors $e) {
                $this->addFieldErrors($form, $e);
            }
        }

        return $this->forward($return->controller, [
            ...$return->attributes,
            ShowInboxController::REFUSED_FORM => $form->createView(),
        ], $return->query)->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function linkedCard(InboxItem $item, string $cardId): ?Card
    {
        return $item->cards->findFirst(static fn (int $key, InboxItemCard $link): bool => (string) $link->card->id === $cardId)?->card;
    }

    /**
     * An error names a field of the form, or the action as a whole, which belongs to the form itself.
     *
     * @param FormInterface<mixed> $form
     */
    private function addFieldErrors(FormInterface $form, DomainErrors $e): void
    {
        foreach ($e->errors as $field => $translationKey) {
            $target = $form->has($field) ? $form->get($field) : $form;
            $target->addError(new FormError($this->translator->trans($translationKey, $e->parameters[$field] ?? [])));
        }
    }
}
