# Mesures de performance

## Procédure

```bash
# Jeu complet, limite de débit relevée (k6 tire depuis une seule IP)
echo "API_RATE_LIMIT=100000" >> .env
docker compose exec -e SEED_SCALE=full app php artisan migrate:fresh --seed
curl -s -o /dev/null "http://localhost:8000/api/v1/events?filter[city]=Abidjan&sort=price"   # échauffement

docker run --rm -i --network billetterie-solution_default -e BASE_URL=http://app:8080 \
  -v "$PWD":/work -w /work grafana/k6 run --summary-export=perf/baseline.json k6/baseline.js
```

k6 tourne dans le réseau Docker du projet : il appelle `app:8080` directement, sans passer par le port publié sur la machine.

## Référence — séance 3

| Élément  | Valeur                                                                         |
| -------- | ------------------------------------------------------------------------------ |
| Date     | 7 décembre 2026                                                                |
| Machine  | Mac de développement (Docker Desktop), OPcache désactivé, `APP_DEBUG=true`     |
| Données  | jeu `full` : 20 000 événements, 513 883 billets                                |
| Scénario | `k6/baseline.js` : 20 VU, 1 min, liste filtrée par ville + tri, puis un détail |
| Requêtes | 1 060, 0 % d'échec                                                             |
| p50      | 629 ms                                                                         |
| p90      | 837 ms                                                                         |
| p95      | **1,06 s** (seuil 500 ms : **dépassé**)                                        |
| Débit    | 17,2 requêtes/s                                                                |

Lecture : chaque liste exécute un `count(*)` de pagination, un `whereHas` sur `venues` et un `withMin` sur `ticket_categories` sans index adapté ; le détail calcule les places restantes par sous-requête sur `tickets`. Pistes pour les séances 4 et 6 : cache du catalogue, index `events(status, starts_at)`, index `tickets(ticket_category_id)` déjà présent via la clé étrangère, réduction du travail par requête.

## Mesure du 15 décembre 2026 — **invalide**

`perf/baseline.json` (même scénario `k6/baseline.js`, 20 VU, 1 min) :

| Élément           | Valeur                                               |
| ----------------- | ---------------------------------------------------- |
| Requêtes          | 825 (13,5 req/s)                                     |
| Échecs HTTP       | **100 %** (seuil `rate<0.01` : **dépassé**)          |
| Check `liste 200` | 0 / 825                                              |
| Détail            | jamais appelé (aucune liste valide, donc aucun `id`) |
| p50               | 505 ms                                               |
| p90               | 666 ms                                               |
| p95               | 727 ms (seuil 500 ms : **dépassé**)                  |
| Max               | 1,36 s                                               |

Toutes les listes ont répondu autre chose que 200 : les temps mesurent des réponses d'erreur, pas le catalogue. Cette mesure **ne remplace pas** la référence de la séance 3. Causes à vérifier avant de relancer :

- `API_RATE_LIMIT` bien relevé (k6 tire depuis une seule IP ; un 429 donnerait ce profil) ;
- jeu `full` bien chargé et échauffement réussi ;
- nom du réseau Docker (`docker network ls`) : il dépend du nom du dossier du projet ;
- code de statut réel : `curl -i "http://localhost:8000/api/v1/events?filter[city]=Abidjan&sort=price"`.

## Historique

| Séance | Changement                                        | p95    | Débit      |
| ------ | ------------------------------------------------- | ------ | ---------- |
| 3      | Référence                                         | 1,06 s | 17,2 req/s |
| —      | Relance du 15/12 (100 % d'échecs, non comparable) | 727 ms | 13,5 req/s |
