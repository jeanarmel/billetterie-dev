# ADR 001 — Stratégie de pagination

- **Ticket** : BIL-106
- **Date** : 2026-12-10
- **Statut** : acceptée

## Contexte

Les listes de l'API doivent être paginées. Laravel propose deux stratégies :

- `paginate()` — pagination par décalage (`LIMIT … OFFSET …`) avec un `COUNT(*)` pour le total
  et le nombre de pages ;
- `cursorPaginate()` — pagination par curseur (`WHERE id > ? ORDER BY id LIMIT …`), sans total.

Il faut choisir laquelle utiliser selon le cas d'usage.

## Protocole de mesure

- Base : jeu **full** (`SEED_SCALE=full`) — **513 883 billets** dans `tickets`.
- Environnement : Docker Compose local (MySQL 8.4), mesure via `php artisan tinker`.
- Requête : `Ticket::orderBy('id')`, **15 éléments par page** (valeur par défaut).
- Page 20 000 = décalage de 299 985 lignes. Pour le curseur, on construit le curseur pointant sur
  le même endroit (`id` du 299 985ᵉ billet) ; on a vérifié que les deux méthodes renvoient
  bien les mêmes lignes.
- Chaque mesure : 1 exécution de chauffe, puis **médiane de 5 exécutions** (`hrtime`).

## Mesures

| Méthode            |  Page 1 | Page 20 000 |
| ------------------ | ------: | ----------: |
| `paginate()`       | 21,2 ms |     59,6 ms |
| `cursorPaginate()` |  0,3 ms |      0,3 ms |

## Analyse

- **`paginate()`** coûte déjà ~21 ms en page 1 : le `COUNT(*)` parcourt toute la table. Plus la
  page est lointaine, plus MySQL doit lire puis jeter de lignes (`OFFSET 299985`) : le temps
  triple ici et croît linéairement avec le numéro de page et la taille de la table. En
  contrepartie, elle fournit le total, le nombre de pages et l'accès direct à n'importe quelle
  page. Les résultats peuvent aussi se décaler si des lignes sont insérées pendant qu'on navigue.
- **`cursorPaginate()`** reste constant (~0,3 ms) quelle que soit la position : la clause
  `WHERE id > ?` utilise l'index de la clé primaire et ne lit que les 15 lignes utiles. Pas de
  total ni de saut à une page arbitraire, seulement « suivant / précédent » ; le tri doit porter
  sur une colonne unique et indexée (ou une combinaison qui l'est).

## Décision

### Catalogue public des événements → `paginate()`

- Le volume est limité (20 000 événements, beaucoup moins une fois filtrés sur `published` et à
  venir) et les utilisateurs consultent presque toujours les premières pages : le surcoût de
  l'offset reste négligeable.
- Le front a besoin du **total de résultats** et de **numéros de page** (« 128 événements »,
  pages 1 2 3 … 9), ce que seule `paginate()` fournit.
- Le catalogue est trié par date (`starts_at`), colonne non unique : `paginate()` le gère
  sans contrainte, alors que le curseur imposerait un tri composite (`starts_at`, `id`).
- À reconsidérer (curseur ou défilement infini) si le catalogue grossit fortement.

### Export de billets → `cursorPaginate()` (ou `lazyById()` / `chunkById()` côté serveur)

- Un export parcourt **toutes** les lignes, séquentiellement : avec l'offset, les dernières pages
  deviennent de plus en plus lentes (60 ms par page à 300 000 lignes, et ça empire), soit un
  coût total quadratique sur des centaines de milliers de billets.
- Le curseur garde un **coût constant par page** et n'exécute pas de `COUNT(*)` inutile.
- Il est **stable** : des billets émis pendant l'export ne provoquent ni doublon ni ligne
  sautée.
- Un export n'a besoin ni du total ni de sauter à la page 12 000 : « page suivante » suffit.

### Script a executer

Script 1 — paginate()

use App\Models\Ticket;

$bench = function (callable $f, int $runs = 5) {
    $f(); // warm-up
    $t = [];
    for ($i = 0; $i < $runs; $i++) {
        $s = hrtime(true);
        $f();
        $t[] = (hrtime(true) - $s) / 1e6;
    }
    sort($t);
return round($t[intdiv($runs, 2)], 1) . ' ms';
};

echo 'paginate page 1 : ' . $bench(fn () => Ticket::orderBy('id')->paginate(15, ['*'], 'page', 1)) . PHP_EOL;
echo 'paginate page 20000 : ' . $bench(fn () => Ticket::orderBy('id')->paginate(15, ['*'], 'page', 20000)) . PHP_EOL;

Script 2 — cursorPaginate()

use App\Models\Ticket;
use Illuminate\Pagination\Cursor;

$bench = function (callable $f, int $runs = 5) {
    $f(); // warm-up
    $t = [];
    for ($i = 0; $i < $runs; $i++) {
        $s = hrtime(true);
        $f();
        $t[] = (hrtime(true) - $s) / 1e6;
    }
    sort($t);
return round($t[intdiv($runs, 2)], 1) . ' ms';
};

// A cursor has no page number: page 20,000 starts after the id of the 299,985th ticket
$perPage = 15;
$page = 20000;
$lastId  = Ticket::orderBy('id')->skip(($page - 1) \* $perPage - 1)->value('id');
$cursor = new Cursor(['id' => $lastId]);

echo 'cursor page 1 : ' . $bench(fn () => Ticket::orderBy('id')->cursorPaginate($perPage)) . PHP_EOL;
echo 'cursor page 20000 : ' . $bench(fn () => Ticket::orderBy('id')->cursorPaginate($perPage, ['*'], 'cursor', $cursor)) . PHP_EOL;

The line that computes $lastId uses an offset itself, so it is slow, but it runs outside $bench and isn't counted in the times. It
only finds where page 20,000 starts so that the cursor reads the same rows as paginate().

- Pour executer sans Tinker
  Enregistrer chaque script dans un fichier par exemple paginate.php et cursor.php, sans la balise <?php. Executer a partir de votre dossier de projet

docker compose exec -T app php artisan tinker --execute="$(cat paginate.php)"
docker compose exec -T app php artisan tinker --execute="$(cat cursor.php)"
