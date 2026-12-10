<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Un seul journal de mouvements V2 fait foi : les installations diminuent le dépôt
 * et augmentent le parc client ; les retours de résiliation font l'inverse.
 * Les écritures sont append-only ; un ajustement documenté corrige une erreur.
 */
final class StockMateriel021I
{
    public const ENTREES = ['entree_achat','entree_retour_resiliation','entree_ajustement','entree_retour_sav'];
    public const SORTIES = ['sortie_installation','sortie_sav','sortie_perte_casse','sortie_ajustement'];
    public const LIBELLES = [
        'entree_achat'=>'Entrée achat',
        'sortie_installation'=>'Installation chez un client',
        'entree_retour_resiliation'=>'Retour après résiliation / retrait',
        'sortie_sav'=>'Sortie SAV / remplacement',
        'entree_retour_sav'=>'Retour SAV au dépôt',
        'sortie_perte_casse'=>'Perte ou casse',
        'entree_ajustement'=>'Ajustement positif d’inventaire',
        'sortie_ajustement'=>'Ajustement négatif d’inventaire',
    ];

    private static function nombre(string|int|float|null $n): BigDecimal
    {
        return BigDecimal::of((string)($n ?? '0'))->toScale(2);
    }

    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    /** Le stock est calculé par article, jamais stocké comme compteur mutable. */
    private function stock(int $societe,int $article,?string $numeroSerie=null): BigDecimal
    {
        $q=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$article);
        if ($numeroSerie !== null) { $q->where('numero_serie',$numeroSerie); }
        $val=$q->selectRaw("COALESCE(SUM(CASE WHEN type LIKE 'entree_%' THEN quantite ELSE -quantite END),0) AS total")->value('total');
        return self::nombre($val);
    }

    private function installe(int $societe,int $article,int $client,?int $site,?string $serie): BigDecimal
    {
        $q=DB::table('mouvements_stock')->where('societe_id',$societe)
            ->where('article_id',$article)->where('client_id',$client)
            ->whereIn('type',['sortie_installation','entree_retour_resiliation']);
        $site===null ? $q->whereNull('site_client_id_021i') : $q->where('site_client_id_021i',$site);
        if ($serie!==null) { $q->where('numero_serie',$serie); }
        return self::nombre($q->selectRaw("COALESCE(SUM(CASE WHEN type = 'sortie_installation' THEN quantite ELSE -quantite END),0) AS total")->value('total'));
    }

    /** Validation et insertion atomiques, avec verrou sur l'article pour sérialiser les sorties concurrentes. */
    public function mouvement(int $societe, array $d, ?int $user): int
    {
        return DB::transaction(function () use ($societe,$d,$user): int {
            // Même ordre de verrous que le dossier 021-J : dossier puis article.
            $suivi021j = null;
            if (isset($d['resiliation_id_021i'])) {
                $suivi021j = DB::table('dossiers_resiliation_021j')
                    ->where('societe_id', $societe)->where('resiliation_id', (int)$d['resiliation_id_021i'])
                    ->lockForUpdate()->first();
                if ($suivi021j !== null && $suivi021j->statut !== 'validee') {
                    self::erreur('resiliation_id_021i', 'Dossier 021-J non validé ou déjà clôturé : retour impossible.');
                }
            }
            $a=DB::table('articles')->where('societe_id',$societe)->where('id',$d['article_id'])->lockForUpdate()->first();
            if (!$a || !$a->actif) { self::erreur('article_id','Article absent ou inactif dans cette société.'); }
            $type=(string)$d['type'];
            if (!isset(self::LIBELLES[$type])) { self::erreur('type','Type de mouvement inconnu.'); }
            $q=self::nombre($d['quantite']);
            if ($q->isLessThanOrEqualTo(BigDecimal::zero())) { self::erreur('quantite','La quantité doit être strictement positive.'); }
            $date=(string)$d['date_mouvement'];
            // Les écritures chronologiques évitent les soldes négatifs cachés dans le passé.
            $dernier=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$a->id)->max('date_mouvement');
            if ($dernier && $date < (string)$dernier) { self::erreur('date_mouvement','Date antérieure au dernier mouvement de cet article ; utiliser une correction datée.'); }
            $client=isset($d['client_id']) ? (int)$d['client_id'] : null;
            $site=isset($d['site_client_id_021i']) ? (int)$d['site_client_id_021i'] : null;
            $resiliation=isset($d['resiliation_id_021i']) ? (int)$d['resiliation_id_021i'] : null;
            $serie=trim((string)($d['numero_serie']??''));
            $serie=$serie!=='' ? $serie : null;
            $associeClient=in_array($type,['sortie_installation','entree_retour_resiliation'],true);
            if ($associeClient && $client===null) { self::erreur('client_id','Client obligatoire pour une installation ou un retour de résiliation.'); }
            if (!$associeClient && ($client!==null || $site!==null || $resiliation!==null)) {
                self::erreur('client_id','Ce mouvement de dépôt ne peut pas être rattaché à un client, site ou dossier de résiliation.');
            }
            if ($client!==null && !DB::table('clients')->where('societe_id',$societe)->where('id',$client)->exists()) {
                self::erreur('client_id','Client inconnu pour cette société.');
            }
            if ($site!==null && !DB::table('sites_clients')->where('societe_id',$societe)->where('client_id',$client)->where('id',$site)->exists()) {
                self::erreur('site_client_id_021i','Le site ne correspond pas au client sélectionné.');
            }
            if ($resiliation!==null) {
                if ($type!=='entree_retour_resiliation') { self::erreur('resiliation_id_021i','Référence de résiliation réservée aux retours.'); }
                $r=DB::table('resiliations')->where('societe_id',$societe)->where('client_id',$client)->where('id',$resiliation)->first();
                if (!$r || !in_array($r->nature,['resiliation','retrait'],true) || $date < $r->date_resiliation) {
                    self::erreur('resiliation_id_021i','Résiliation/retrait introuvable, d’un autre client ou postérieur au retour.');
                }
            }
            if ((bool)$a->suivi_serie_021i && $serie===null) { self::erreur('numero_serie','Numéro de série obligatoire pour cet article.'); }
            if ($serie!==null && !$q->isEqualTo(BigDecimal::one())) { self::erreur('quantite','Un mouvement avec numéro de série doit porter sur une seule unité.'); }
            $stock=$this->stock($societe,(int)$a->id);
            if (in_array($type,self::SORTIES,true) && $stock->isLessThan($q)) {
                self::erreur('quantite','Stock insuffisant : sortie impossible.');
            }
            if ($type==='entree_retour_resiliation' && $this->installe($societe,(int)$a->id,(int)$client,$site,$serie)->isLessThan($q)) {
                self::erreur('quantite','Retour impossible : quantité supérieure au matériel installé chez ce client et ce site.');
            }
            if ($suivi021j !== null) {
                if ($type !== 'entree_retour_resiliation' || (int)$suivi021j->client_id !== $client
                    || $suivi021j->nature === 'suspension'
                    || ($suivi021j->site_client_id !== null && (int)$suivi021j->site_client_id !== $site)) {
                    self::erreur('resiliation_id_021i', 'Retour non conforme au client, au site ou à la nature du dossier.');
                }
                $attendu = DB::table('materiel_resiliation_021j')
                    ->where('societe_id', $societe)->where('dossier_id', $suivi021j->id)
                    ->where('article_id', $a->id);
                $site===null ? $attendu->whereNull('site_client_id') : $attendu->where('site_client_id', $site);
                $serie===null ? $attendu->whereNull('numero_serie') : $attendu->where('numero_serie', $serie);
                $total = self::nombre($attendu->sum('quantite_attendue'));
                if ($total->isLessThanOrEqualTo(BigDecimal::zero())) {
                    self::erreur('article_id', 'Ce matériel ne figure pas dans le relevé validé de ce dossier.');
                }
                $fait = DB::table('mouvements_stock')->where('societe_id', $societe)
                    ->where('resiliation_id_021i', $suivi021j->resiliation_id)
                    ->where('article_id', $a->id)->where('type','entree_retour_resiliation');
                $site===null ? $fait->whereNull('site_client_id_021i') : $fait->where('site_client_id_021i', $site);
                $serie===null ? $fait->whereNull('numero_serie') : $fait->where('numero_serie', $serie);
                if ($total->minus(self::nombre($fait->sum('quantite')))->isLessThan($q)) {
                    self::erreur('quantite', 'Retour supérieur à la quantité restant à restituer dans le dossier.');
                }
            }
            if ($serie!==null) {
                $soldeSerie=$this->stock($societe,(int)$a->id,$serie);
                if (in_array($type,self::SORTIES,true) && $soldeSerie->isLessThan(BigDecimal::one())) {
                    self::erreur('numero_serie','Cette série n’est pas disponible au dépôt.');
                }
                if (in_array($type,self::ENTREES,true) && $soldeSerie->isGreaterThanOrEqualTo(BigDecimal::one())) {
                    self::erreur('numero_serie','Cette série est déjà présente au dépôt.');
                }
                // Une série déjà installée ne peut pas être réintroduite par un faux achat
                // ou un ajustement : seul le retour physique du client autorise son entrée.
                if (in_array($type,['sortie_installation','entree_achat','entree_ajustement','entree_retour_sav'],true)) {
                    $ailleurs=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$a->id)
                        ->where('numero_serie',$serie)->whereIn('type',['sortie_installation','entree_retour_resiliation'])
                        ->selectRaw("COALESCE(SUM(CASE WHEN type='sortie_installation' THEN quantite ELSE -quantite END),0) AS total")->value('total');
                    if (self::nombre($ailleurs)->isGreaterThan(BigDecimal::zero())) { self::erreur('numero_serie','Cette série est encore affectée à un client : retour physique obligatoire avant toute nouvelle affectation.'); }
                }
            }
            if (DB::table('mouvements_stock')->where('societe_id',$societe)
                ->where('operation_uuid_021i',$d['operation_uuid_021i'])->exists()) {
                self::erreur('operation_uuid_021i','Ce mouvement a déjà été enregistré. Actualisez le formulaire avant un nouvel envoi.');
            }
            $id=(int)DB::table('mouvements_stock')->insertGetId([
                'societe_id'=>$societe,'date_mouvement'=>$date,'article_id'=>$a->id,
                'type'=>$type,'quantite'=>(string)$q,'client_id'=>$client,
                'site_client_id_021i'=>$site,'resiliation_id_021i'=>$resiliation,
                'numero_serie'=>$serie,'reference_document'=>$d['reference_document']??null,
                'observations'=>$d['observations']??null,'operation_uuid_021i'=>$d['operation_uuid_021i'],
                'created_by'=>$user,
            ]);
            DB::table('audit_log')->insert([
                'societe_id'=>$societe,'user_id'=>$user,'table_name'=>'mouvements_stock',
                'row_id'=>$id,'action'=>'create','avant'=>null,'apres'=>json_encode([
                    'type'=>$type,'article_id'=>$a->id,'client_id'=>$client,'site_client_id_021i'=>$site,
                    'resiliation_id_021i'=>$resiliation,'quantite'=>(string)$q,'numero_serie'=>$serie,
                    'reference_document'=>$d['reference_document']??null,
                ], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            ]);
            return $id;
        },3);
    }

    public function inventaire(int $societe,?string $au=null): \Illuminate\Support\Collection
    {
        return DB::table('articles as a')
            ->leftJoin('mouvements_stock as m',static function($j) use ($au):void {
                $j->on('m.article_id','=','a.id')->on('m.societe_id','=','a.societe_id');
                if ($au!==null) { $j->where('m.date_mouvement','<=',$au); }
            })
            ->where('a.societe_id',$societe)
            ->select(['a.id','a.reference','a.designation','a.categorie','a.unite','a.seuil_alerte','a.prix_achat','a.actif','a.suivi_serie_021i'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'entree_%' THEN m.quantite ELSE 0 END),0) AS entrees")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'sortie_%' THEN m.quantite ELSE 0 END),0) AS sorties")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'entree_%' THEN m.quantite WHEN m.type LIKE 'sortie_%' THEN -m.quantite ELSE 0 END),0) AS disponible")
            ->groupBy('a.id','a.reference','a.designation','a.categorie','a.unite','a.seuil_alerte','a.prix_achat','a.actif','a.suivi_serie_021i')
            ->orderBy('a.designation')->get();
    }

    public function materielClients(int $societe,?int $client=null): \Illuminate\Support\Collection
    {
        $q=DB::table('mouvements_stock as m')
            ->join('articles as a',static function($j):void { $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id'); })
            ->join('clients as c',static function($j):void { $j->on('c.id','=','m.client_id')->on('c.societe_id','=','m.societe_id'); })
            ->leftJoin('sites_clients as s',static function($j):void { $j->on('s.id','=','m.site_client_id_021i')->on('s.societe_id','=','m.societe_id'); })
            ->where('m.societe_id',$societe)->whereIn('m.type',['sortie_installation','entree_retour_resiliation']);
        if($client!==null) { $q->where('m.client_id',$client); }
        return $q->select(['m.article_id','m.client_id','m.site_client_id_021i','a.reference','a.designation','c.code as client_code','c.nom as client_nom','s.nom as site_nom'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type='sortie_installation' THEN m.quantite ELSE -m.quantite END),0) AS installe")
            ->groupBy('m.article_id','m.client_id','m.site_client_id_021i','a.reference','a.designation','c.code','c.nom','s.nom')
            ->havingRaw('installe > 0')->orderBy('c.nom')->orderBy('a.designation')->get();
    }

    public function seriesInstallees(int $societe,?int $client=null): \Illuminate\Support\Collection
    {
        $q=DB::table('mouvements_stock as m')->join('articles as a',static function($j):void {
            $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id');
        })->where('m.societe_id',$societe)->whereIn('m.type',['sortie_installation','entree_retour_resiliation'])
            ->whereNotNull('m.numero_serie');
        if($client!==null) { $q->where('m.client_id',$client); }
        return $q->select(['m.article_id','m.client_id','m.site_client_id_021i','m.numero_serie','a.designation'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type='sortie_installation' THEN m.quantite ELSE -m.quantite END),0) AS solde")
            ->groupBy('m.article_id','m.client_id','m.site_client_id_021i','m.numero_serie','a.designation')
            ->havingRaw('solde > 0')->orderBy('a.designation')->get();
    }
}
