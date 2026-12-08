# Tester Centreon Broker PHP avec NagVis 1.10.7

La classe PHP ouvre une connexion PDO à MariaDB et demande les objets de la carte. Pour la recette PHP, affecter le backend centreon_php à la carte de test. Chaque accès aux états utilise directement MariaDB.

## Installation native

Sur le serveur AlmaLinux, depuis le dossier contenant les fichiers PHP (`files/` dans le dépôt) :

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

## Ouvrir les ressources dans Centreon 23.10

Installer également le point de redirection dans le répertoire web de NagVis :

```bash
sudo install -m 0644 centreon-resource.php /usr/share/nagvis/share/server/core/centreon-resource.php
```

Pour désinstaller la redirection, rétablir d’abord les anciennes URL dans NagVis, y compris les URL définies directement sur les objets. Supprimer ensuite le fichier installé.

```bash
sudo rm -- /usr/share/nagvis/share/server/core/centreon-resource.php
```

Dans **Options → Configuration générale → defaults**, reporter les valeurs ci-dessous. Elles supposent NagVis sous `/nagvis` et Centreon sous `/centreon` sur la même origine. Conserver les réglages de chemins existants, notamment `htmlbase` et `htmlcgi`. Dans l’IHM, coller uniquement la valeur de chaque champ, sans guillemets. Le clic utilise la session NagVis existante et le lecteur SQL du backend. Centreon applique ensuite les droits de la session Centreon.

```ini
hosturl="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&type=host&name=[host_name]"
serviceurl="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&type=service&name=[host_name]&service=[service_description]"
hostgroupurl="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&type=hostgroup&name=[hostgroup_name]"
servicegroupurl="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&type=servicegroup&name=[servicegroup_name]"
dyngroupurl="/nagvis/server/core/centreon-resource.php?backend=centreon_php&type=dyngroup&name=[dyngroup_name]"
aggrurl="/nagvis/server/core/centreon-resource.php?backend=centreon_php&type=aggr&name=[aggr_name]"
host_downtime_url="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&map=[map_name]&object=[obj_id]"
host_ack_url="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&map=[map_name]&object=[obj_id]"
service_downtime_url="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&map=[map_name]&object=[obj_id]"
service_ack_url="/nagvis/server/core/centreon-resource.php?backend=[backend_id]&map=[map_name]&object=[obj_id]"
```

Un clic sur un hôte ouvre sa fiche et remplit la recherche Centreon pour afficher cet hôte et ses services. Un clic sur un service cible son nom et celui de son hôte dans la liste et ouvre sa fiche. Les liens de maintenance et d’acquittement utilisent la même recherche. Les groupes Centreon ouvrent une liste filtrée par identifiant de groupe. Pour les groupes dynamiques et agrégations propres à NagVis, le lien lance une recherche textuelle sur le nom ; pour afficher une sélection précise, enregistrer le filtre voulu dans Centreon et copier son URL dans l’objet NagVis. Adapter `centreon_php` si le backend porte un autre nom.

Les quatre liens de menu ouvrent la fiche ciblée ; choisir et confirmer l’acquittement ou la maintenance dans Centreon. Dans le modèle contextuel standard de NagVis 1.10.7, l’entrée associée à `host_ack_url` est libellée « replanifier le prochain contrôle ». L’action d’acquittement native de NagVis est distincte. Pour ouvrir les sous-cartes, la valeur native de `mapurl` est `[htmlbase]/index.php?mod=Map&act=view&show=[map_name]`.

## Recette sur le serveur

1. Sur une copie de la carte lente, sélectionner `centreon_php`. Vérifier les éventuels backend_id définis sur les objets.
2. Comparer un hôte et un service avec Centreon, puis un groupe, un acquittement et une maintenance réels.
3. Fermer les autres cartes, puis relever trois durées de `Map/getMapObjects` sur cette carte PHP dans les outils réseau du navigateur. Conserver la première mesure séparément.
4. Si les états et les temps sont satisfaisants, réutiliser l’identifiant attendu par les anciennes cartes au moment de la bascule.

## Couverture et limites

Test local avec PHP 8.2, l’interface de NagVis 1.10.7, MariaDB 10.11 et les tables de Broker de Centreon 23.10.11. Les données de test couvrent les listes, états hôte/service, compteurs de groupes et relations parent/enfant. Le débit sur les cartes de production et le calcul des états des groupes dynamiques et des agrégations restent à vérifier. Les variables personnalisées des hôtes et services proviennent de centreon_storage.customvariables (droit SELECT). La recette locale couvre les noms identiques sur deux objets, les valeurs vides et les objets en attente de contrôle. Elle utilise le nom des groupes comme alias d’affichage.

### Navigation testée dans Chromium

NagVis 1.10.7 et Centreon Web 23.10.11 étaient installés sous la même origine, avec une session ouverte dans chaque application. Le backend PHP lisait directement MariaDB. Le jeu de supervision provenait d’un Engine/Broker 24.10, recopié dans les tables de test 23.10.11.

| Clic depuis la carte | Résultat dans Centreon |
| --- | --- |
| Hôte et service | Fiche de `centreon-local` ouverte avec cinq lignes (l’hôte et ses quatre services). Clic sur `REST-CRITICAL` : une seule ligne et la fiche du service ouverte. |
| Groupes | Filtre `lab-hosts` avec six ressources. Filtre `lab-services` avec quatre services. |
| Groupe dynamique et agrégation | Recherche sur le nom de l’objet. Les deux exemples ont retrouvé respectivement `REST-OK` et `REST-WARNING`. |
| Menu contextuel hôte et service | Les entrées de maintenance et de replanification ouvrent la fiche dans un nouvel onglet. Aucune action de supervision soumise. |

Adaptation de la classe historique sous GPL v2. [Source du fork utilisé](https://github.com/Nc51z/Nagvis-Centreon-backend-module/blob/95cac64c3aa3cf40d624937fc862b4bfe060bfc9/GlobalBackendcentreonbroker.php) · [Schéma Broker testé](https://github.com/centreon/centreon/blob/centreon-web-23.10.11/centreon/www/install/installBroker.sql)
