Fortitude — Livraison 021-I : Stock et parc installé par client

Cette livraison réutilise strictement les tables V2 articles et mouvements_stock.
Elle n'inclut aucune donnée réelle provenant d'un classeur utilisateur.

À retenir :
- ENTREE ACHAT = augmentation du dépôt.
- SORTIE INSTALLATION = diminution du dépôt, augmentation du parc chez le client et éventuellement son site.
- ENTREE RETOUR RESILIATION = diminution du parc chez le client et augmentation du dépôt, seulement après restitution physique documentée.
- Une résiliation administrative seule n'entraîne PAS d'entrée automatique : la 021-J introduira les restitutions attendues et le workflow de clôture.
- Aucun stock négatif autorisé par les mouvements nouveaux ; aucun retour supérieur à l'installé.
- Le journal existant n'est pas vidé. Les anciennes lignes sans site ou numéro de série restent sans ces informations ; l'application ne les invente pas.
- Un stock par société (pas encore multi-dépôts), sans affectation financière automatique.

Lancer toutes les commandes de guide une par une, sur une seule ligne sous Windows CMD.
