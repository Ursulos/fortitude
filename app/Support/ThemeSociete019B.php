<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Thèmes visuels non contractuels, par société active.
 * Aucun droit d'accès ni calcul métier n'est modifié par cette classe.
 * Les valeurs de couleurs proviennent exclusivement d'une palette statique approuvée.
 */
final class ThemeSociete019B
{
    /** @return array{key:string,accent:string,soft:string,ink:string,nom:string,initiales:string,metier:string,logo:string} */
    public static function pour(?object $societe): array
    {
        $nom = trim((string) ($societe->nom ?? 'Fortitude Partners'));
        $code = mb_strtolower(\Illuminate\Support\Str::ascii((string) ($societe->code ?? '')));
        $identite = mb_strtolower(\Illuminate\Support\Str::ascii($nom.' '.$code));

        // Détection contrôlée : se base sur la société SELECTionnée en session,
        // pas sur un champ soumis par le navigateur ou un paramètre d'URL.
        $key = 'holding';
        foreach (['nexora','argos','aegis','sentinel','asteria','aurion'] as $possible) {
            if (str_contains($identite, $possible)) {
                $key = $possible;
                break;
            }
        }
        $palettes = [
            'holding'  => ['#B78C3C','#FBF3E3','#16263E','FP','Vision, stratégie et performance'],
            'nexora'   => ['#8740C5','#F4EBFC','#271536','N','Développement commercial et coordination'],
            'argos'    => ['#057EB3','#E7F6FC','#102D43','A','Vidéosurveillance et technologie'],
            'aegis'    => ['#BF2C45','#FCECF0','#351725','A','Télésurveillance et alarmes'],
            'sentinel' => ['#9F7629','#FBF4E5','#302719','S','Sécurité et intervention terrain'],
            'asteria'  => ['#376F9C','#EAF3FA','#142C46','A','Ressources humaines et administration'],
            'aurion'   => ['#267C4C','#E9F7EF','#143622','A','Finance, facturation et recouvrement'],
        ];
        [$accent,$soft,$ink,$initiales,$metier] = $palettes[$key];
        // Liste fermée : le navigateur ne peut pas fournir un chemin de logo arbitraire.
        $logo = 'brands/019c/'.$key.'.svg';
        return compact('key','accent','soft','ink','nom','initiales','metier','logo');
    }
}
