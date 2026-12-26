<?php
declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Résumé de notifications envoyé par e-mail (texte simple, lisible sur téléphone). */
final class NotificationsFortitude039 extends Mailable
{
    /** @param list<array{titre:string, message:string, niveau:int, societe:string, url:string}> $elements */
    public function __construct(public readonly string $nom, public readonly array $elements)
    {
    }

    public function envelope(): Envelope
    {
        $urgents = count(array_filter($this->elements, static fn (array $e): bool => $e['niveau'] === 3));
        $n = count($this->elements);

        return new Envelope(subject: 'Fortitude : '.$n.' notification'.($n > 1 ? 's' : '').($urgents > 0 ? ' dont '.$urgents.' urgente'.($urgents > 1 ? 's' : '') : ''));
    }

    public function content(): Content
    {
        return new Content(text: 'notifications039.mail');
    }
}
