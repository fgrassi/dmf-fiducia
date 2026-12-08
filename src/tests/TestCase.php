<?php

namespace Tests;

use App\Models\NoticeSetting;
use DOMDocument;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        NoticeSetting::flush();
    }

    /** Todo e-mail que um teste mandou pelo mailer array tem assunto e HTML sem {{variável}} sobrando e sem tag fora de ordem. */
    protected function tearDown(): void
    {
        if (! $this->status()->isFailure() && ! $this->status()->isError() && $this->app?->resolved('mail.manager')) {
            $problems = [];

            foreach (Mail::mailer('array')->getSymfonyTransport()->messages() as $sent) {
                $message = $sent->getOriginalMessage();
                $html = (string) $message->getHtmlBody();

                preg_match('/\{\{\w*\}\}/', $message->getSubject().$html) && $problems[] = "{$message->getSubject()}: variável sem troca";

                foreach ($this->htmlErrors($html) as $error) {
                    $problems[] = "{$message->getSubject()}: HTML mal formado ({$error})";
                }
            }

            $this->assertSame([], $problems);
        }

        parent::tearDown();
    }

    /** @return list<string> erros do parser de HTML (tag fechada sem abrir, fora de ordem) */
    protected function htmlErrors(string $html): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        (new DOMDocument)->loadHTML('<body>'.$html.'</body>');

        $errors = array_map(fn ($error) => trim($error->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $errors;
    }

    /**
     * Assuntos dos e-mails enviados pelo mailer array (MAIL_MAILER do phpunit.xml).
     * Os avisos ao financeiro usam Mail::html, que o Mail::fake() não intercepta.
     *
     * @return Collection<int, string>
     */
    protected function sentSubjects(): Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $m) => $m->getOriginalMessage()->getSubject())
            ->values();
    }

    /** Corpo HTML de todos os e-mails enviados pelo mailer array, um depois do outro. */
    protected function sentHtml(): string
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $m) => $m->getOriginalMessage()->getHtmlBody())
            ->implode('');
    }

    /**
     * Destinatários do primeiro e-mail enviado pelo mailer array: Para ('to'), Cópia ('cc') ou Responder para ('replyTo').
     *
     * @return list<string>
     */
    protected function sentRecipients(string $header = 'to'): array
    {
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();

        return array_map(fn ($address) => $address->getAddress(), $message->{'get'.ucfirst($header)}());
    }
}
