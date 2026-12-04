<?php

declare(strict_types=1);

namespace App\Registration;

use App\Error\ErrorResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Неподходящий query списка личного кабинета (page, page_size, period)
 * возвращает общий ErrorResponse с кодом `invalid_registration_query`. Проверка
 * выполняется после аутентификации, поэтому гость получает 401, а не 422.
 * У деталей места и группы query-параметров нет, поэтому их здесь нет.
 */
final class MyRegistrationsQueryExceptionListener
{
    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
    public function respond(ExceptionEvent $event): void
    {
        if (!in_array($event->getRequest()->attributes->get('_route'), ['listMyRegistrations', 'listCabinetEvents'], true)) {
            return;
        }
        $error = $event->getThrowable();
        if (!$error instanceof HttpExceptionInterface || 422 !== $error->getStatusCode() || !$error->getPrevious() instanceof ValidationFailedException) {
            return;
        }
        $response = ErrorResponse::json('invalid_registration_query', 'Проверьте параметры записей личного кабинета.', status: 422);
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
