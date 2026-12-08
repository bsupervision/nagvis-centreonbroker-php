# Tester Centreon Broker PHP avec NagVis 1.10.7

La classe PHP ouvre une connexion PDO à MariaDB et demande les objets de la carte. Pour la recette PHP, affecter le backend centreon_php à la carte de test. Chaque accès aux états utilise directement MariaDB.

## Installation native

Sur le serveur AlmaLinux, depuis le dossier contenant le fichier livré :

```bash
php --ri pdo_mysql
sudo install -m 0644 GlobalBackendcentreonbroker.php /usr/share/nagvis/share/server/core/classes/GlobalBackendcentreonbroker.php
```

Le chemin correspond à la trace de l’instance active. Le PHP utilisé par Apache ou PHP-FPM doit aussi charger pdo_mysql. Sur une installation avec le PHP système AlmaLinux, le paquet correspondant est php-mysqlnd. En conteneur, reconstruire l’image du dépôt pour inclure la classe et le pilote.

## Déclarer le backend de test

Dans **Gérer les backends**, choisir le type `centreonbroker` et l’identifiant `centreon_php`. Équivalent dans le nagvis.ini.php actif :

```ini
[backend_centreon_php]
backendtype="centreonbroker"
dbhost="127.0.0.1"
dbport=3306
dbname="centreon_storage"
dbuser="nagvis_bridge"
dbpass="REMPLACER_SUR_LE_SERVEUR"
```

Utiliser le mot de passe du lecteur MariaDB déjà créé, dans la configuration locale accessible à PHP. En conteneur, utiliser le nom réseau du serveur MariaDB. Pour limiter le périmètre à un poller, ajouter `dbinstancename="nom exact"`. Sans ce réglage, les hôtes activés de tous les pollers sont visibles. Le backend refuse le mode de filtrage par utilisateur Centreon. Les droits d’accès aux cartes restent ceux de NagVis.

## Recette sur le serveur

1. Sur une copie de la carte lente, sélectionner `centreon_php`. Vérifier les éventuels backend_id définis sur les objets.
2. Comparer un hôte et un service avec Centreon, puis un groupe, un acquittement et une maintenance réels.
3. Fermer les autres cartes, puis relever trois durées de `Map/getMapObjects` sur cette carte PHP dans les outils réseau du navigateur. Conserver la première mesure séparément.
4. Si les états et les temps sont satisfaisants, réutiliser l’identifiant attendu par les anciennes cartes au moment de la bascule.

## Couverture et limites

Test local avec PHP 8.2, l’interface de NagVis 1.10.7, MariaDB 10.11 et les tables de Broker de Centreon 23.10.11. Les données de test couvrent les listes, états hôte/service, compteurs de groupes et relations parent/enfant. Le débit réel, l’affichage dans le navigateur, les cartes dynamiques et les agrégations sur incidents simultanément acquittés et en maintenance nécessitent une recette dédiée. Les variables personnalisées des hôtes et services proviennent de centreon_storage.customvariables (droit SELECT). La recette locale couvre les noms identiques sur deux objets, les valeurs vides et les objets en attente de contrôle. Elle utilise le nom des groupes comme alias d’affichage.

Adaptation de la classe historique sous GPL v2. [Source du fork utilisé](https://github.com/Nc51z/Nagvis-Centreon-backend-module/blob/95cac64c3aa3cf40d624937fc862b4bfe060bfc9/GlobalBackendcentreonbroker.php) · [Schéma Broker testé](https://github.com/centreon/centreon/blob/centreon-web-23.10.11/centreon/www/install/installBroker.sql)
