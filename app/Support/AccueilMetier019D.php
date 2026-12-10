<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Libellés métier de la page d'accueil. Présentation uniquement.
 * Ne détermine ni la présence d'un module ni ses autorisations.
 */
final class AccueilMetier019D
{
    /**
     * @return array{sur_titre:string,titre:string,description:string,raccourcis:list<array{label:string,sous_titre:string,route:string,modele:class-string,icone:string}>}
     */
    public static function pour(string $cle): array
    {
        $accueils = [
            'holding' => [
                'Pilotage du groupe',
                'Vue de gestion consolidée',
                'Organisation, gouvernance et suivi des sociétés du groupe.',
                [
                    ['Clients', 'Répertoire de la société active', 'clients.index', \App\Models\Client::class, 'clients'],
                    ['Mon travail', 'Tâches et notifications', 'travail018.index', \App\Models\TacheOperationnelle::class, 'tasks'],
                ],
            ],
            'nexora' => [
                'Développement commercial',
                'Suivi commercial',
                'Prospection, coordination des affaires et suivi des engagements.',
                [
                    ['Prospects et devis', 'Opportunités et proformas', 'commercial.index', \App\Models\Prospect::class, 'briefcase'],
                    ['Portefeuille clients', 'Clients et contacts', 'clients.index', \App\Models\Client::class, 'clients'],
                    ['Contrats', 'Engagements et échéances', 'contrats.index', \App\Models\Prospect::class, 'contract'],
                    ['Mon travail', 'Relances et coordination', 'travail018.index', \App\Models\TacheOperationnelle::class, 'tasks'],
                ],
            ],
            'argos' => [
                'Vidéosurveillance et technologie',
                'Suivi des installations',
                'Clients, équipements surveillés et interventions de service.',
                [
                    ['Clients et sites', 'Fiches clients et implantations', 'clients.index', \App\Models\Client::class, 'clients'],
                    ['Service et maintenance', 'Tickets et interventions', 'operations.index', \App\Models\TicketService::class, 'wrench'],
                    ['Contrats', 'Prestations et échéances', 'contrats.index', \App\Models\Prospect::class, 'contract'],
                    ['Mon travail', 'Planning des actions', 'travail018.index', \App\Models\TacheOperationnelle::class, 'tasks'],
                ],
            ],
            'aegis' => [
                'Télésurveillance et alarmes',
                'Suivi de l\'activité',
                'Clients sous contrat, demandes de service et suivi opérationnel.',
                [
                    ['Clients et agences', 'Portefeuille et implantations', 'clients.index', \App\Models\Client::class, 'clients'],
                    ['SAV et interventions', 'Tickets et maintenance', 'operations.index', \App\Models\TicketService::class, 'wrench'],
                    ['Contrats', 'Prestations et échéances', 'contrats.index', \App\Models\Prospect::class, 'contract'],
                    ['Recouvrement', 'Soldes et relances', 'recouvrement.index', \App\Models\RecouvrementDossier::class, 'wallet'],
                ],
            ],
            'sentinel' => [
                'Intervention et sécurité terrain',
                'Pilotage opérationnel',
                'Suivi des prestations, des demandes et des actions de terrain.',
                [
                    ['Clients', 'Portefeuille et sites', 'clients.index', \App\Models\Client::class, 'clients'],
                    ['Interventions de service', 'Tickets et suivi', 'operations.index', \App\Models\TicketService::class, 'wrench'],
                    ['Contrats', 'Prestations contractuelles', 'contrats.index', \App\Models\Prospect::class, 'contract'],
                    ['Mon travail', 'Affectations et échéances', 'travail018.index', \App\Models\TacheOperationnelle::class, 'tasks'],
                ],
            ],
            'asteria' => [
                'RH, juridique et administration',
                'Suivi administratif',
                'Coordination des demandes et des actions administratives.',
                [
                    ['Mon travail', 'Tâches et suivis', 'travail018.index', \App\Models\TacheOperationnelle::class, 'tasks'],
                    ['Clients internes', 'Répertoire accessible', 'clients.index', \App\Models\Client::class, 'clients'],
                    ['Contrats', 'Contrats accessibles', 'contrats.index', \App\Models\Prospect::class, 'contract'],
                ],
            ],
            'aurion' => [
                'Finance et contrôle de gestion',
                'Pilotage financier',
                'Facturation, encaissements, recouvrement et trésorerie.',
                [
                    ['Facturation', 'Journal des factures', 'factures.index', \App\Models\Facture::class, 'invoice'],
                    ['Recouvrement', 'Situation et relances', 'recouvrement.index', \App\Models\RecouvrementDossier::class, 'wallet'],
                    ['Trésorerie', 'Prévisions de trésorerie', 'tresorerie.index', \App\Models\PrevisionTresorerie::class, 'finance'],
                    ['Fournisseurs', 'Factures et règlements', 'fournisseurs.index', \App\Models\FactureFournisseur::class, 'receipt'],
                ],
            ],
        ];

        [$surTitre, $titre, $description, $raccourcis] = $accueils[$cle] ?? $accueils['holding'];
        return [
            'sur_titre' => $surTitre,
            'titre' => $titre,
            'description' => $description,
            'raccourcis' => array_map(static fn (array $r): array => [
                'label' => $r[0],
                'sous_titre' => $r[1],
                'route' => $r[2],
                'modele' => $r[3],
                'icone' => $r[4],
            ], $raccourcis),
        ];
    }
}
