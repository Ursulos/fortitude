<?php
declare(strict_types=1);

namespace App\Support;

/** Types d'alarme, priorités et délais cibles de prise en charge (en secondes) de la télésurveillance. */
final class CatalogueAlarmes035
{
    public const TYPES = ['panique' => 'Panique / agression', 'incendie' => 'Incendie', 'intrusion' => 'Intrusion', 'autoprotection' => 'Autoprotection / sabotage',
        'technique' => 'Défaut technique', 'coupure' => 'Coupure secteur / batterie', 'test' => 'Test cyclique'];
    /** 1 = urgence vitale ou incendie, 4 = test. */
    public const PRIORITES = ['panique' => 1, 'incendie' => 1, 'intrusion' => 2, 'autoprotection' => 2, 'technique' => 3, 'coupure' => 3, 'test' => 4];
    public const DELAIS_CIBLES = [1 => 60, 2 => 120, 3 => 900, 4 => 3600];
    public const STATUTS = ['nouvelle' => 'Nouvelle', 'en_traitement' => 'En traitement', 'levee_doute' => 'Levée de doute', 'intervention' => 'Intervention demandée', 'cloturee' => 'Clôturée'];
    public const RESULTATS = ['fausse_alarme' => 'Fausse alarme', 'alarme_confirmee' => 'Alarme confirmée', 'test' => 'Test', 'technique' => 'Défaut technique', 'sans_suite' => 'Sans suite'];
    public const ACTIONS = ['prise_en_charge' => 'Prise en charge', 'appel_contact' => 'Appel d’un contact', 'appel_site' => 'Appel du site', 'forces_ordre' => 'Forces de l’ordre / secours alertés',
        'intervention' => 'Intervention demandée', 'arrivee_site' => 'Intervenant sur place', 'note' => 'Note', 'cloture' => 'Clôture'];
    public const ACTIONS_SAISIES = ['appel_contact', 'appel_site', 'forces_ordre', 'intervention', 'arrivee_site', 'note'];
    public const RESULTATS_APPEL = ['joint' => 'Joint', 'injoignable' => 'Injoignable', 'pas_de_reponse' => 'Pas de réponse', 'mot_de_passe_correct' => 'Joint, mot de passe correct',
        'mot_de_passe_incorrect' => 'Joint, mot de passe incorrect'];
    public const STATUTS_ABONNE = ['actif' => 'Actif', 'suspendu' => 'Suspendu', 'resilie' => 'Résilié'];
    public const LIENS = ['responsable' => 'Responsable', 'proprietaire' => 'Propriétaire', 'gardien' => 'Gardien', 'voisin' => 'Voisin', 'famille' => 'Famille', 'technicien' => 'Technicien', 'autre' => 'Autre'];
    public const FAUSSES_ALARMES_SEUIL = 3;
}
