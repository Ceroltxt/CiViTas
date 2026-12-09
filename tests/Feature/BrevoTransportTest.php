<?php

use App\Mail\Transport\BrevoTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

beforeEach(function () {
    Http::preventStrayRequests();
});

it('registers the brevo mail transport', function () {
    expect(Mail::mailer('brevo')->getSymfonyTransport())
        ->toBeInstanceOf(BrevoTransport::class);
});

it('sends transactional emails through brevo', function () {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'messageId' => '<test-message@example.com>',
        ], 201),
    ]);

    $email = (new Email)
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Teste Civitas')
        ->text('Mensagem de teste')
        ->html('<p>Mensagem de teste</p>');

    $transport = new BrevoTransport('fake-api-key');
    $result = $transport->send($email);

    expect($result->getMessageId())
        ->toBe('<test-message@example.com>');

    Http::assertSent(function (Request $request) {
        return $request->url() === 'https://api.brevo.com/v3/smtp/email'
            && $request->hasHeader('api-key', 'fake-api-key')
            && $request['sender']['email'] === 'sender@example.com'
            && $request['to'][0]['email'] === 'recipient@example.com'
            && $request['subject'] === 'Teste Civitas'
            && $request['textContent'] === 'Mensagem de teste'
            && $request['htmlContent'] === '<p>Mensagem de teste</p>';
    });

    Http::assertSentCount(1);
});

it('rejects missing api credentials without sending requests', function () {
    Http::fake();

    $email = (new Email)
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Teste')
        ->text('Teste');

    expect(fn () => (new BrevoTransport(''))->send($email))
        ->toThrow(TransportException::class, 'Brevo API key is missing.');

    Http::assertNothingSent();
});

it('reports rejected emails without exposing credentials', function () {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([
            'message' => 'Unauthorized',
        ], 401),
    ]);

    $email = (new Email)
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Teste')
        ->text('Teste');

    expect(fn () => (new BrevoTransport('fake-api-key'))->send($email))
        ->toThrow(TransportException::class, 'Brevo rejected the email. HTTP 401');
});

it('rejects responses without a message id', function () {
    Http::fake([
        'https://api.brevo.com/v3/smtp/email' => Http::response([], 201),
    ]);

    $email = (new Email)
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Teste')
        ->text('Teste');

    expect(fn () => (new BrevoTransport('fake-api-key'))->send($email))
        ->toThrow(TransportException::class, 'Brevo did not return a message ID.');
});
