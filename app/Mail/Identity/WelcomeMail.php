<?php

namespace App\Mail\Identity;

use App\Models\Identity\Funcionario;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

class WelcomeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Funcionario $funcionario
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Confirme seu e-mail — CiViTas',
        );
    }

    public function content(): Content
    {
        $expiresInMinutes = 60;

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes($expiresInMinutes),
            [
                'id' => $this->funcionario->getKey(),
                'hash' => sha1(
                    $this->funcionario->getEmailForVerification()
                ),
            ]
        );

        return new Content(
            view: 'emails.welcome',
            with: [
                'nome' => $this->funcionario->nome,
                'verificationUrl' => $verificationUrl,
                'expiresInMinutes' => $expiresInMinutes,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
