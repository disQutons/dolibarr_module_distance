# Distance pour [DOLIBARR ERP & CRM](https://www.dolibarr.org)

![Logo Dolibarr module Distance](img/readme_logo.png)

## Caractéristiques
Module permettant de connaître la distance et le temps de trajet entre votre structure et chacun de vos tiers :
- Calcul automatique par les moyens suivants : pied, vélo ou voiture (chaque mode pouvant être activé ou non)
- Affichage sur une ligne, sur la fiche tiers et dans l'infobulle au survol d'un tiers : temps de trajet pour chaque mode, et kilomètres pour la voiture
- Calcul possible depuis chaque établissement (module GRH) : chaque utilisateur voit les distances depuis le sien
- Page récapitulative des distances de tous les tiers
- Services gratuits basés sur OpenStreetMap : Nominatim pour le géocodage et OSRM pour les itinéraires, avec possibilité d'utiliser vos propres serveurs

## Données envoyées à l'extérieur
Le module n'envoie **aucune statistique d'utilisation**. Il contacte uniquement les deux services nécessaires au calcul, dont les adresses sont modifiables dans la configuration :
- **Géocodage (Nominatim)** : l'adresse du tiers (rue, code postal, ville, pays), celle de votre structure ou de l'établissement, et l'e-mail de contact si vous l'avez renseigné. Le nom du tiers n'est pas envoyé.
- **Itinéraires (OSRM)** : les coordonnées GPS de départ et d'arrivée.

Chaque requête comporte aussi, comme tout appel web, l'adresse IP de votre serveur ; celles vers Nominatim portent le User-Agent configuré.

Ces appels ont lieu à la création ou à la modification d'un tiers dont les distances ne sont pas encore calculées, lors d'un recalcul manuel, d'un calcul en masse ou de la tâche planifiée des établissements. Les adresses déjà trouvées sont conservées dans Dolibarr et ne sont pas redemandées. Pour qu'aucune donnée ne parte vers des serveurs publics, indiquez vos propres serveurs Nominatim et OSRM.

## Compatibilité
Dolibarr 20 à 24 (testé sur chacune de ces versions), PHP 7.1 minimum.

## Installation
Vous pouvez copier ces fichiers directement dans le dossier custom/distance de votre Dolibarr. Vous pouvez également télécharger la dernière release disponible sur Dolistore


## Captures d'écrans
![Module_distance_image1](img/readme_screenshot1.png)
![Module_distance_image2](img/readme_screenshot2.png)

## Nous soutenir
Nous avons consacré du temps bénévole pour créer un module utile à tous. Si vous souhaitez soutenir notre association et nous aider à développer de nouveaux modules, n’hésitez pas à nous encourager :
[Faire un don à l'association disQutons](https://disqutons.fr/url/don)


## Traductions/Translations
Les traductions peuvent être effectuées manuellement en éditant des fichiers dans les répertoires de modules sous `langs`.
Translations can be completed manually by editing files in the module directories under `langs`.


## Améliorer le module
Si vous souhaitez participer à l'amélioration de ce module, n'hésitez pas à rejoindre le [projet sur GitHub](https://github.com/disQutons/dolibarr_module_distance)

En cas de bug ou si vous avez des propositions d'amélioration, n'hésitez pas à [créer une nouvelle issue](https://github.com/disQutons/dolibarr_module_distance/issues)


## Licences
Le module est sous la licence [GPLv3 (GNU/GPL v3)](https://www.gnu.org/licenses/gpl-3.0.html). Voir le fichier `COPYING`.
