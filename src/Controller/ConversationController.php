<?php

namespace App\Controller;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationPublisher;
use App\Conversation\ConversationState;
use App\Conversation\ConversationStore;
use App\Conversation\Message\PostVisitorMessage;
use App\Conversation\Message\ResetConversation;
use App\Conversation\Message\RunTurn;
use App\Conversation\PendingInterventions;
use App\Conversation\VisitorIdentity;
use App\Dto\VisitorMessageInput;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\Mercure\Exception\ExceptionInterface as MercureException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Uid\Uuid;

final class ConversationController extends AbstractController
{
    private const int STALE_CHAIN_SECONDS = 30;
    private const int MAX_PENDING_INTERVENTIONS = 5;

    public function __construct(
        private readonly ConversationStore $store,
        private readonly ConversationPublisher $publisher,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/', name: 'app_conversation', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $visitorId = $request->cookies->getString(VisitorIdentity::COOKIE);
        $isNewVisitor = !VisitorIdentity::isValid($visitorId);
        if ($isNewVisitor) {
            $visitorId = VisitorIdentity::generate();
        }

        $available = true;

        try {
            $state = $this->store->load();

            if ($state->isStale($this->clock->now(), self::STALE_CHAIN_SECONDS)) {
                $this->bus->dispatch(new RunTurn($state->epoch, $state->tick));
            }
        } catch (\Exception $e) {
            $this->logger->error('Unable to load or relaunch the conversation: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $state = ConversationState::initial();
            $available = false;
        }

        $response = $this->render('conversation.html.twig', [
            'state' => $state,
            'available' => $available,
        ]);

        if ($isNewVisitor) {
            $response->headers->setCookie(VisitorIdentity::cookie($visitorId, $request->isSecure()));
        }

        return $response;
    }

    #[Route('/conversation/messages', name: 'app_conversation_message', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('conversation', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    #[RateLimit('conversation_message')]
    public function postMessage(
        Request $request,
        #[MapRequestPayload(acceptFormat: 'json')] VisitorMessageInput $input,
        PendingInterventions $pendingInterventions,
    ): JsonResponse {
        $visitorLabel = $this->visitorLabel($request);
        if ($visitorLabel === null) {
            return $this->json(['error' => 'Recharge la page pour pouvoir intervenir.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $state = $this->store->load();
            if ($pendingInterventions->count($state) >= self::MAX_PENDING_INTERVENTIONS) {
                return $this->json(['error' => 'Trop de messages en attente, réessaie dans un instant.'], Response::HTTP_TOO_MANY_REQUESTS);
            }

            $entry = new ConversationEntry(Uuid::v7()->toRfc4122(), Author::Visitor, $visitorLabel, trim($input->message), $this->clock->now());
            $this->bus->dispatch(new PostVisitorMessage($state->epoch, $entry));
        } catch (\Exception $e) {
            $this->logger->error('Unable to queue the intervention: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $this->json(['error' => 'Service momentanément indisponible.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            $this->store->requestInterrupt($state->epoch, $entry->id);
        } catch (\Exception $e) {
            $this->logger->warning('Unable to signal the intervention to the turn in progress: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }

        try {
            $this->publisher->visitor($state->epoch, $entry);
        } catch (MercureException $e) {
            $this->logger->warning('Unable to broadcast the intervention: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }

        return $this->json(['id' => $entry->id], Response::HTTP_ACCEPTED);
    }

    #[Route('/conversation/reset', name: 'app_conversation_reset', methods: ['POST'], format: 'json')]
    #[IsCsrfTokenValid('conversation', tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
    #[RateLimit('conversation_reset', key: 'global')]
    public function reset(Request $request): JsonResponse
    {
        $visitorLabel = $this->visitorLabel($request);
        if ($visitorLabel === null) {
            return $this->json(['error' => 'Recharge la page pour pouvoir réinitialiser la conversation.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $state = $this->store->load();
            $this->bus->dispatch(new ResetConversation($visitorLabel));
            $this->store->requestCancel($state->epoch);
        } catch (\Exception $e) {
            $this->logger->error('Unable to queue the reset: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $this->json(['error' => 'Service momentanément indisponible.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->json(['status' => 'accepted'], Response::HTTP_ACCEPTED);
    }

    private function visitorLabel(Request $request): ?string
    {
        $visitorId = $request->cookies->getString(VisitorIdentity::COOKIE);

        return VisitorIdentity::isValid($visitorId) ? VisitorIdentity::label($visitorId) : null;
    }
}
