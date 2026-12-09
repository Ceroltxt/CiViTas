<?php

namespace App\Mail\Transport;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class BrevoTransport extends AbstractTransport
{
    public function __construct(
        private readonly string $apiKey,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();

        if (! $email instanceof Email) {
            throw new TransportException('Unsupported email format.');
        }

        if ($this->apiKey === '') {
            throw new TransportException('Brevo API key is missing.');
        }

        if ($email->getAttachments() !== []) {
            throw new TransportException('Attachments are not supported by this transport.');
        }

        $address = static fn (Address $item): array => array_filter([
            'email' => $item->getAddress(),
            'name' => $item->getName(),
        ]);

        $payload = [
            'sender' => $address($message->getEnvelope()->getSender()),
            'subject' => $email->getSubject(),
        ];

        foreach ([
            'to' => $email->getTo(),
            'cc' => $email->getCc(),
            'bcc' => $email->getBcc(),
        ] as $field => $addresses) {
            if ($addresses !== []) {
                $payload[$field] = array_map($address, $addresses);
            }
        }

        if ($email->getReplyTo() !== []) {
            $payload['replyTo'] = $address($email->getReplyTo()[0]);
        }

        if ($email->getHtmlBody() !== null) {
            $payload['htmlContent'] = $email->getHtmlBody();
        }

        if ($email->getTextBody() !== null) {
            $payload['textContent'] = $email->getTextBody();
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['api-key' => $this->apiKey])
                ->connectTimeout(5)
                ->timeout(15)
                ->post('https://api.brevo.com/v3/smtp/email', $payload);
        } catch (\Exception) {
            throw new TransportException('Brevo connection failed.');
        }

        if (! $response->successful()) {
            throw new TransportException(
                'Brevo rejected the email. HTTP '.$response->status()
            );
        }

        $messageId = $response->json('messageId');

        if (! is_string($messageId) || $messageId === '') {
            throw new TransportException('Brevo did not return a message ID.');
        }

        $message->setMessageId($messageId);
    }

    public function __toString(): string
    {
        return 'brevo';
    }
}
