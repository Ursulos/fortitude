<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\Schema;

/** Outils communs aux fournisseurs. */
trait Outils039
{
    private function tables(string ...$tables): bool
    {
        foreach ($tables as $t) {
            if (! Schema::hasTable($t)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $roles @param list<string> $attendus */
    private function aRole(array $roles, array $attendus): bool
    {
        return array_intersect($roles, $attendus) !== [];
    }

    /** @return array{cle:string, niveau:int, titre:string, message:string, lien:string, date:string, actionnable:bool} */
    private function element(string $cle, int $niveau, string $titre, string $message, string $lien, mixed $date, bool $actionnable): array
    {
        return ['cle' => mb_substr($cle, 0, 120), 'niveau' => $niveau, 'titre' => $titre, 'message' => mb_substr($message, 0, 300), 'lien' => $lien, 'date' => (string) $date, 'actionnable' => $actionnable];
    }

    private function mga(mixed $v): string
    {
        return number_format((float) $v, 0, ',', ' ').' MGA';
    }

    private function jma(mixed $d): string
    {
        return \Illuminate\Support\Carbon::parse((string) $d)->format('d/m/Y');
    }
}
