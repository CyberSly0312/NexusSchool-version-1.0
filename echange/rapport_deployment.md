RAPPORT TECHNIQUE – PROBLÈME DE DÉPLOIEMENT NEXUSSCHOOL
1. Présentation du projet

Nom du projet : NexusSchool
Framework : Laravel 12.63.0
Interface d'administration : Filament 5.6.8
Version PHP : 8.4.29
Système d'exploitation : Debian Linux
Serveur : PHP Artisan Development Server
Accès distant : Tailscale VPN
Adresse IP Tailscale du serveur : 100.86.117.84
Port utilisé : 8000
Répertoire du projet :

bash
/var/www/html/NexusSchool-version-1.0


NexusSchool est une application de gestion scolaire basée sur Laravel, avec une architecture multi-tenant et plusieurs espaces d'administration, notamment un panneau Super Admin développé avec Filament.

2. Objectif du déploiement

L'objectif est de rendre l'application NexusSchool accessible à distance depuis d'autres appareils connectés au même réseau Tailscale.

L'adresse souhaitée pour accéder au panneau Super Admin est :

text
http://100.86.117.84:8000/super-admin


L'application fonctionne localement, mais son accès distant présente un problème.

3. Problème rencontré

Lorsque j'accède à l'application depuis le serveur avec :

text
http://127.0.0.1:8000/super-admin


Laravel répond correctement.

Une redirection vers la page de connexion Filament est notamment observée :

text
HTTP/1.1 302 Found
Location: http://127.0.0.1:8000/super-admin/login


Cependant, lorsque j'utilise :

text
http://100.86.117.84:8000/super-admin


j'obtiens une erreur HTTP 404 Not Found.

Un test effectué initialement avant de modifier l'adresse d'écoute du serveur produisait également une erreur de connexion.

4. Configurations déjà effectuées
A. Configuration du serveur Laravel

Le serveur Laravel est démarré avec :

bash
php artisan serve --host=0.0.0.0 --port=8000


Laravel confirme :

text
INFO Server running on [http://0.0.0.0:8000].


Cela permet au serveur d'écouter sur toutes les interfaces réseau.

B. Vérification du port 8000

Commande exécutée :

bash
sudo ss -lntp | grep 8000


Résultat :

text
LISTEN 0 4096 0.0.0.0:8000 0.0.0.0:* users:(("php8.4",pid=29878,fd=6))


Le serveur PHP écoute donc bien sur toutes les interfaces.

C. Configuration Tailscale

Commande :

bash
tailscale ip -4


Résultat :

text
100.86.117.84


Vérification de l'interface :

bash
ip addr show tailscale0


Résultat :

text
inet 100.86.117.84/32 scope global tailscale0


Tailscale semble correctement configuré sur le serveur.

D. Vérification du pare-feu

Commande :

bash
sudo ufw status


Résultat :

text
Status: inactive


Des règles ont été ajoutées :

bash
sudo ufw allow 800
sudo ufw allow 8000


Mais UFW reste désactivé.

E. Correction des permissions Laravel

Une erreur initiale concernait les permissions d'écriture dans storage/logs/laravel.log.

Les commandes suivantes ont été exécutées :

bash
sudo chown -R ollama:www-data storage bootstrap/cache

sudo chmod -R 775 storage bootstrap/cache


Les problèmes de permissions ont été corrigés.

F. Nettoyage du cache Laravel

Commande exécutée :

bash
php artisan optimize:clear


Tous les caches ont été nettoyés avec succès.

5. Vérification des routes Filament

Commande :

bash
php artisan route:list --path=super-admin


Résultat : Laravel identifie correctement 33 routes liées au panneau Super Admin.

La route principale existe :

text
GET|HEAD super-admin
filament.super-admin.pages.super-admin-dashboard


La route de connexion existe également :

text
GET|HEAD super-admin/login
filament.super-admin.auth.login


Cela confirme que les routes Filament sont enregistrées.

6. Configuration de l'environnement Laravel

La commande :

bash
php artisan about


retourne notamment :

text
Laravel Version: 12.63.0
PHP Version: 8.4.29
Environment: local
Debug Mode: ENABLED
URL: 100.86.117.84:8000
Timezone: Africa/Ouagadougou
Database: sqlite
Session: database
Cache: database


L'application utilise donc bien l'adresse IP Tailscale dans sa configuration URL.

7. Élément suspect identifié : middleware personnalisé

L'analyse des routes avec :

bash
php artisan route:list --path=super-admin -v


a révélé que les routes du panneau Super Admin utilisent le middleware personnalisé suivant :

text
App\Http\Middleware\EnsureCentralDomain


Ce middleware intervient dans le traitement des requêtes du panneau Super Admin.

Une hypothèse importante est qu'il pourrait rejeter les requêtes dont le domaine HTTP correspond à l'adresse IP Tailscale :

text
100.86.117.84


Il pourrait notamment exister une vérification restrictive du domaine central dans ce middleware.

Cette hypothèse reste à confirmer par l'analyse du code source.

8. Ce que je demande à l'IA de faire

Je souhaite que tu effectues un diagnostic technique approfondi du problème.

Voici les tâches demandées :

Analyser le middleware EnsureCentralDomain.php.
Vérifier la configuration du domaine central dans Laravel.
Examiner les fichiers de configuration Filament, notamment le provider du panneau Super Admin.
Vérifier les éventuelles restrictions basées sur request()->getHost(), request()->getHttpHost() ou APP_URL.
Examiner les éventuelles règles multi-tenant qui pourraient bloquer les adresses IP au lieu des domaines.
Vérifier la gestion des sessions, cookies et redirections lorsque l'application est accessible via Tailscale.
Identifier précisément pourquoi la route /super-admin répond localement mais retourne 404 lorsqu'elle est appelée avec l'adresse IP Tailscale.
Proposer une correction propre et sécurisée qui conserve l'architecture multi-tenant existante.
9. Résultat attendu

Je souhaite obtenir :

Un accès fonctionnel à NexusSchool depuis le réseau Tailscale.
Un accès au panneau Super Admin via :
text
http://100.86.117.84:8000/super-admin

Une redirection correcte vers :
text
http://100.86.117.84:8000/super-admin/login

Un fonctionnement normal de l'authentification Filament.
La conservation du fonctionnement des domaines centraux et des sous-domaines des établissements scolaires.
Aucune régression dans l'architecture multi-tenant.

IMPORTANT : Ne propose pas de supprimer le middleware EnsureCentralDomain sans comprendre son rôle. Il faut corriger la logique de reconnaissance du domaine central tout en préservant la sécurité et l'isolation des tenants.

Avant toute modification, demande et analyse les fichiers concernés. Fournis ensuite les modifications exactes, fichier par fichier, avec les commandes de vérification.

10. Conclusion

Le serveur Laravel fonctionne et écoute sur 0.0.0.0:8000. Tailscale possède une adresse IP valide. Les routes Filament sont enregistrées et les permissions Laravel ont été corrigées.

Le problème restant concerne vraisemblablement la gestion des requêtes HTTP lorsque l'application est appelée via l'adresse IP Tailscale plutôt que via localhost.

La priorité est donc d'identifier la cause du HTTP 404, en examinant particulièrement le middleware EnsureCentralDomain et la configuration du domaine central de NexusSchool.
