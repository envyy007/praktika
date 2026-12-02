<?php
/**
 * Подбор рецептов по имеющимся продуктам.
 * Два режима: список совпадений (show=1) и одно случайное блюдо «Мне повезёт» (pick=1).
 * Отмеченные продукты хранятся в сессии; живой счётчик обновляется через api.php?action=pantry.
 */
require_once __DIR__ . '/inc/ui.php';

// Группы продуктов для формы (порядок массива = порядок вывода на странице)
$kinds = [
    'dairy' => 'Молочное и яйца',
    'fresh' => 'Овощи и грибы',
    'meat'  => 'Мясо и рыба',
    'grain' => 'Крупы, мука и хлеб',
    'fruit' => 'Фрукты и ягоды',
    'spice' => 'Специи, соусы и прочее',
];
$all = q('SELECT id, name, kind FROM ingredients WHERE kind <> "pantry" ORDER BY name');
$groups = [];
foreach ($all as $i) {
    // Неизвестная группа (например, ингредиент, добавленный пользователем) попадает в «прочее»
    $k = isset($kinds[$i['kind']]) ? $i['kind'] : 'spice';
    $groups[$k][] = $i;
}

// Сохранение отмеченных продуктов в сессию и переход к результатам
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
    $have = array_map('intval', (array)($_POST['have'] ?? []));
    $_SESSION['pantry'] = array_values(array_unique(array_filter($have)));
    redirect('random.php?show=1');
}
if (isset($_GET['clear'])) { unset($_SESSION['pantry']); redirect('random.php'); }

$have = (array)($_SESSION['pantry'] ?? []);
$show = isset($_GET['show']) || isset($_GET['pick']);
$pickMode = isset($_GET['pick']);

// Параметры результатов: допустимое число недостающих, категория, сортировка
$max = (int)($_GET['max'] ?? MAX_MISSING);
if ($max < 0 || $max > 3) $max = MAX_MISSING;
$cat = (string)($_GET['cat'] ?? '');
if (!isset(categories()[$cat])) $cat = '';
$sort = (string)($_GET['sort'] ?? 'match');
if (!in_array($sort, ['match', 'rating', 'time'], true)) $sort = 'match';

$filtered = []; $pick = null; $pickMissing = []; $catCounts = []; $total = 0;

if ($show && $have) {
    // Отбор по допустимому числу недостающих и подсчёт по категориям
    foreach (pantry_matches($have) as $m) {
        if (count($m['miss']) > $max) continue;
        $ck = $m['r']['category'];
        $catCounts[$ck] = ($catCounts[$ck] ?? 0) + 1;
        if ($cat === '' || $ck === $cat) $filtered[] = $m;
    }
    $total = count($filtered);
    // Сортировка: меньше докупок -> выше совпадение -> выше рейтинг
    usort($filtered, function ($x, $y) use ($sort) {
        if ($sort === 'time') return $x['r']['minutes'] <=> $y['r']['minutes'];
        if ($sort === 'rating') return $y['r']['rating_avg'] <=> $x['r']['rating_avg'];
        $mx = count($x['miss']); $my = count($y['miss']);
        if ($mx !== $my) return $mx <=> $my;
        if ($x['pct'] !== $y['pct']) return $y['pct'] <=> $x['pct'];
        return $y['r']['rating_avg'] <=> $x['r']['rating_avg'];
    });
    if ($pickMode && $filtered) {
        // «Мне повезёт»: случайный рецепт среди лучших по числу докупок
        $best = min(array_map(function ($m) { return count($m['miss']); }, $filtered));
        $short = array_values(array_filter($filtered, function ($m) use ($best) { return count($m['miss']) <= $best + 1; }));
        $chosen = $short[random_int(0, count($short) - 1)];
        $pick = $chosen['r'];
        $pickMissing = $chosen['miss'];
    }
}

/** Ссылка на результаты с сохранением текущих параметров (можно переопределить через $over). */
function match_url(int $max, string $cat, string $sort, array $over = []): string
{
    $p = array_merge(['show' => 1, 'max' => $max, 'cat' => $cat, 'sort' => $sort], $over);
    if ($p['cat'] === '') unset($p['cat']);
    return 'random.php?' . http_build_query($p);
}

page_top('Подбор по продуктам', 'Отметьте продукты, которые есть дома, — каталог покажет подходящие рецепты, процент совпадения и что нужно докупить.', 'random');
?>
<section class="page-head">
  <p class="eyebrow">Подбор по продуктам</p>
  <h1>Что приготовить<br>из того, что есть дома</h1>
  <p class="lead">Отметьте продукты — каталог сразу посчитает, сколько рецептов вам подходит, покажет процент
  совпадения и список докупок. Не хочется выбирать? Нажмите «Мне повезёт». Соль, перец, сахар, масло и вода
  считаются базовыми и в расчёт не берутся.</p>
</section>

<?php if ($show && !$have): ?>
  <section class="panel">
    <div class="empty"><h3>Сначала отметьте продукты</h3><p>Без списка ингредиентов подбор невозможен.</p>
      <a class="btn btn-solid" href="<?= e(base_url('random.php')) ?>">Выбрать продукты</a></div>
  </section>
<?php elseif ($show && $pickMode): ?>
  <section class="panel">
    <?php if (!$pick): ?>
      <div class="empty"><h3>Подходящего блюда нет</h3>
        <p>Отмечено <?= count($have) ?> <?= plural(count($have), ['продукт','продукта','продуктов']) ?>. Добавьте ещё несколько позиций или увеличьте число докупок.</p>
        <a class="btn btn-solid" href="<?= e(base_url(match_url($max, $cat, $sort))) ?>">К списку вариантов</a></div>
    <?php else: $c = categories()[$pick['category']]; ?>
      <div class="panel-head"><h2>Вам подойдёт</h2>
        <span class="tag tag-ok">подходящих вариантов: <?= $total ?></span></div>
      <div class="pick-result">
        <div class="recipe-glyph" style="--tint:<?= $c['tint'] ?>;--ink:<?= $c['ink'] ?>"><?= dish_icon($pick['category']) ?></div>
        <div>
          <h2 style="font-size:28px;margin-bottom:8px"><a href="<?= e(base_url('recipe.php?id=' . (int)$pick['id'])) ?>"><?= e($pick['title']) ?></a></h2>
          <div class="meta-row">
            <span class="tag"><?= e($c['n']) ?></span>
            <span class="tag"><?= icon('clock', 13) ?> <?= (int)$pick['minutes'] ?> мин</span>
            <span class="tag"><?= e($pick['difficulty']) ?></span>
            <span class="tag"><?= star_bar((float)$pick['rating_avg'], 13) ?> <?= number_format((float)$pick['rating_avg'], 1, '.', '') ?></span>
          </div>
          <?php if ($pickMissing): ?>
            <p class="small" style="margin:12px 0 4px"><b>Докупить:</b></p>
            <div class="tags"><?php foreach ($pickMissing as $m): ?><span class="tag tag-accent"><?= e($m['name']) ?></span><?php endforeach; ?></div>
          <?php else: ?>
            <div class="note" style="margin-top:12px">Всё необходимое у вас уже есть.</div>
          <?php endif; ?>
          <div class="btn-row" style="margin-top:16px">
            <a class="btn btn-solid" href="<?= e(base_url('recipe.php?id=' . (int)$pick['id'])) ?>">Открыть рецепт</a>
            <a class="btn btn-quiet" href="<?= e(base_url(match_url($max, $cat, $sort, ['pick' => 1]))) ?>"><?= icon('dice', 15) ?> Другой вариант</a>
            <a class="btn btn-quiet" href="<?= e(base_url(match_url($max, $cat, $sort))) ?>">Все варианты</a>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </section>
<?php elseif ($show): ?>
  <section class="panel">
    <div class="panel-head"><h2>Вам подойдёт</h2>
      <span class="tag tag-ok"><?= $total ?> <?= plural($total, ['рецепт','рецепта','рецептов']) ?></span>
      <p class="sub">Отмечено <?= count($have) ?> <?= plural(count($have), ['продукт','продукта','продуктов']) ?> · базовые продукты учтены автоматически</p></div>

    <form class="filters" method="get" action="<?= e(base_url('random.php')) ?>">
      <input type="hidden" name="show" value="1">
      <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php endif; ?>
      <div class="field"><label for="pantry-max">Не хватает не более</label>
        <select id="pantry-max" name="max">
          <?php for ($i = 0; $i <= 3; $i++): ?>
            <option value="<?= $i ?>"<?= $max === $i ? ' selected' : '' ?>><?= $i === 0 ? 'всё есть' : $i . ' ' . plural($i, ['ингредиент','ингредиента','ингредиентов']) ?></option>
          <?php endfor; ?>
        </select></div>
      <div class="field"><label for="pantry-sort">Сортировка</label>
        <select id="pantry-sort" name="sort">
          <option value="match"<?= $sort === 'match' ? ' selected' : '' ?>>по совпадению</option>
          <option value="rating"<?= $sort === 'rating' ? ' selected' : '' ?>>по оценке</option>
          <option value="time"<?= $sort === 'time' ? ' selected' : '' ?>>сначала быстрые</option>
        </select></div>
      <button class="btn btn-solid" type="submit">Применить</button>
      <a class="btn btn-quiet" href="<?= e(base_url(match_url($max, $cat, $sort, ['pick' => 1]))) ?>"><?= icon('dice', 15) ?> Мне повезёт</a>
    </form>

    <div class="chips">
      <a class="chip<?= $cat === '' ? ' on' : '' ?>" href="<?= e(base_url(match_url($max, '', $sort))) ?>">Все (<?= array_sum($catCounts) ?>)</a>
      <?php foreach (categories() as $k => $c): if (empty($catCounts[$k])) continue; ?>
        <a class="chip<?= $cat === $k ? ' on' : '' ?>" href="<?= e(base_url(match_url($max, $k, $sort))) ?>"><?= e($c['n']) ?> (<?= $catCounts[$k] ?>)</a>
      <?php endforeach; ?>
    </div>

    <?php if (!$filtered): ?>
      <div class="empty"><h3>Ничего не найдено</h3>
        <p>Увеличьте допустимое число докупок, снимите фильтр категории или добавьте продуктов.</p></div>
    <?php else: ?>
      <div class="grid">
        <?php foreach (array_slice($filtered, 0, 12) as $m): $r = $m['r']; $c = categories()[$r['category']]; $missN = count($m['miss']); ?>
          <article class="card match-card">
            <a class="card-media" href="<?= e(base_url('recipe.php?id=' . (int)$r['id'])) ?>" style="--tint:<?= $c['tint'] ?>;--ink:<?= $c['ink'] ?>">
              <span class="card-glyph"><?= dish_icon($r['category']) ?></span>
              <span class="card-cat"><?= e($c['n']) ?></span>
              <span class="match-badge<?= $missN === 0 ? ' ok' : '' ?>"><?= $m['pct'] ?>%</span>
            </a>
            <div class="card-body">
              <a class="card-title" href="<?= e(base_url('recipe.php?id=' . (int)$r['id'])) ?>"><?= e($r['title']) ?></a>
              <p class="card-meta"><?= (int)$r['minutes'] ?> мин · <?= e($r['difficulty']) ?></p>
              <div class="match-bar"><span class="match-fill" style="width:<?= $m['pct'] ?>%"></span></div>
              <p class="match-info">Есть <?= $m['have'] ?> из <?= $m['need'] ?> ингредиентов</p>
              <?php if ($missN): ?>
                <div class="tags miss-chips"><?php foreach ($m['miss'] as $x): ?><span class="tag tag-accent"><?= e($x['name']) ?></span><?php endforeach; ?></div>
              <?php else: ?>
                <p class="match-info ok">Всё необходимое уже есть</p>
              <?php endif; ?>
              <div class="card-foot"><?= star_bar((float)$r['rating_avg']) ?>
                <span class="rate-num"><?= number_format((float)$r['rating_avg'], 1, '.', '') ?></span>
                <span class="rate-cnt">(<?= (int)$r['rating_count'] ?>)</span></div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
      <?php if ($total > 12): ?><p class="muted small" style="margin-top:14px">Показаны 12 из <?= $total ?>. Уточните категорию или уменьшите число докупок.</p><?php endif; ?>
    <?php endif; ?>
  </section>
<?php endif; ?>

<section class="panel">
  <div class="panel-head"><h2>Что есть дома</h2>
    <span class="tag">отмечено: <b id="pantry-count">0</b></span>
    <p class="sub">Отметьте продукты — подбор сохранится на время сеанса</p></div>

  <div class="field" style="max-width:340px"><label for="pantry-search">Поиск продукта</label>
    <input id="pantry-search" type="text" placeholder="например, творог"></div>

  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <div id="pantry">
      <?php foreach ($kinds as $kind => $label): if (empty($groups[$kind])) continue; ?>
        <div class="pantry-group" data-group="<?= e($kind) ?>">
          <h3><?= e($label) ?> <button type="button" class="btn btn-quiet btn-sm" data-group-toggle="<?= e($kind) ?>">все / снять</button></h3>
          <div class="pantry">
            <?php foreach ($groups[$kind] as $i): ?>
              <label><input type="checkbox" name="have[]" value="<?= (int)$i['id'] ?>"<?= in_array((int)$i['id'], $have, true) ? ' checked' : '' ?>><span><?= e($i['name']) ?></span></label>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="pantry-bar">
      <button class="btn btn-solid" type="submit" id="pantry-submit"><?= icon('dice', 16) ?> <span id="pantry-submit-text">Подобрать блюдо</span></button>
      <a class="btn btn-quiet" href="<?= e(base_url('random.php?clear=1')) ?>">Очистить</a>
      <span class="muted small" id="pantry-live"></span>
    </div>
  </form>
</section>
<?php page_bottom(); ?>
