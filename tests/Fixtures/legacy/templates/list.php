<h1><?= h($title) ?></h1>
<?php foreach ($rows as $row): ?>
<p><?php echo $row['name'] ?></p>
<?php endforeach ?>
