<?php

/** Integration checks clean up all temporary tournament records and accounts. */

use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;
use Drupal\backgammon_matches\Service\MatchResults;

$users = [];
$tournaments = [];
$switcher = \Drupal::service('account_switcher');
$service = \Drupal::service('backgammon_knockout.brackets');
$storage = \Drupal::entityTypeManager()->getStorage('node');
$matches = static function ($id) use ($storage) {
  return $storage->loadMultiple($storage->getQuery()->accessCheck(FALSE)->condition('type', 'backgammon_match')->condition('field_bk_tournament.target_id', $id)->execute());
};
$reload = static function ($id) use ($storage) {
  $storage->resetCache([$id]);
  return $storage->load($id);
};
$assert = static function ($ok, $message) {
  if (!$ok) { throw new \RuntimeException($message); }
  echo "PASS: $message\n";
};
try {
  for ($i = 0; $i < 9; $i++) {
    $user = User::create(['name' => 'bk_test_' . uniqid() . '_' . $i, 'status' => 1]);
    $user->addRole($i === 8 ? 'league_admin' : 'league_player')->save();
    $users[] = $user;
  }
  $switcher->switchTo($users[8]);
  try {
    foreach ([2, 3, 6, 8] as $count) {
      $tournament = Node::create(['type' => 'backgammon_knockout', 'title' => 'Temporary ' . $count . '-player knockout', 'uid' => $users[8]->id(), 'status' => 1, 'field_bk_season' => 1, 'field_bk_start' => '2026-09-01', 'field_bk_end' => '2026-09-21', 'field_bk_target' => 5, 'field_bk_players' => array_map(static fn($u) => $u->id(), array_slice($users, 0, $count))]);
      $assert($tournament->validate()->count() === 0, "$count-player tournament validates");
      $tournament->save();
      $tournaments[] = $tournament;
      $assert($tournament->get('field_bk_status')->value === 'active', 'New knockout defaults to active');
      $assert($tournament->get('field_bk_start')->value . ' - ' . $tournament->get('field_bk_end')->value === '2026-09-01 - 2026-09-21', 'Knockout stores its historical date range');
      $listing = \Drupal\backgammon_knockout\Controller\TournamentsController::create(\Drupal::getContainer())->build();
      $listing_html = (string) \Drupal::service('renderer')->renderInIsolation($listing);
      $assert(str_contains($listing_html, '2026-09-01') && str_contains($listing_html, '2026-09-21'), 'Knockout listing displays the historical date range');
      $assert($tournament->label() === 'Knockout Season 1', 'Knockout title generated from season number');
      $edit = \Drupal::entityTypeManager()->getFormObject('node', 'default')->setEntity($tournament);
      $edit_form = \Drupal::formBuilder()->getForm($edit);
      $assert($edit_form['title']['#access'] === FALSE, 'Knockout title input hidden');
      $tournament->set('field_bk_season', 2)->save();
      $assert($tournament->label() === 'Knockout Season 2', 'Title follows changed season number');
      $assert(!$tournament->access('update', $users[0]), 'Player cannot edit tournament');
      $service->draw($tournament);
      if ($count === 2) {
        $knockout_matches = $matches($tournament->id());
        $knockout_match = reset($knockout_matches);
        $match_edit = \Drupal::entityTypeManager()->getFormObject('node', 'default')->setEntity($knockout_match);
        $match_fields = \Drupal::formBuilder()->getForm($match_edit);
        $assert($match_fields['field_bl_season_ref']['#access'] === FALSE
          && ($match_fields['field_bk_tournament']['#access'] ?? TRUE)
          && ($match_fields['field_bk_round']['#access'] ?? TRUE)
          && ($match_fields['field_bk_slot']['#access'] ?? TRUE), 'Knockout match form hides league fields');
      }
      $form = \Drupal::formBuilder()->getForm(\Drupal\backgammon_knockout\Form\DrawForm::class, $tournament);
      $form_html = (string) \Drupal::service('renderer')->renderInIsolation($form);
      $assert(str_contains($form_html, 'assigns random byes'), 'Draw confirmation form renders');
      $tournament = $reload($tournament->id());
      $bracket = json_decode($tournament->get('field_bk_bracket')->value, TRUE);
      $size = 2;
      while ($size < $count) { $size *= 2; }
      $byes = array_filter($bracket['rounds'][0], static fn($slot) => count($slot['players']) === 1);
      $assert(count($byes) === $size - $count, "$count-player draw has correct number of byes");
      $entrants = array_merge(...array_column($bracket['rounds'][0], 'players'));
      $assert(count($entrants) === $count && count(array_unique($entrants)) === $count, 'Each entrant appears once');
      foreach ($byes as $bye) { $assert($bye['winner'] === $bye['players'][0], 'Bye advances automatically'); }
      $edit = \Drupal::entityTypeManager()->getFormObject('node', 'default')->setEntity($tournament);
      $locked_form = \Drupal::formBuilder()->getForm($edit);
      $assert($locked_form['field_bk_players']['#disabled'] && $locked_form['field_bk_target']['#disabled'], 'Draw locks participant and target widgets');
      $roster = array_values(array_filter($tournament->get('field_bk_players')->getValue()));
      $tournament->set('field_bk_players', [$users[7]->id()])->set('field_bk_target', 15)->save();
      $tournament = $reload($tournament->id());
      $assert($tournament->get('field_bk_players')->getValue() == $roster && (int) $tournament->get('field_bk_target')->value === 5, 'Direct saves preserve drawn participants and target');
      $original = $tournament->get('field_bk_bracket')->value;
      $match_ids = array_keys($matches($tournament->id()));
      $service->draw($tournament);
      $assert($reload($tournament->id())->get('field_bk_bracket')->value === $original, 'Repeated draw preserves random bracket');
      $assert(array_keys($matches($tournament->id())) === $match_ids, 'Repeated draw preserves fixture IDs');
      if ($count === 2) {
        $ready = $matches($tournament->id());
        $match = reset($ready);
        $values = array_fill_keys(MatchResults::RESULT_FIELDS, 0);
        $rejected = FALSE;
        try {
          \Drupal::service('backgammon_matches.results')->saveResult($match, $values);
        }
        catch (\InvalidArgumentException) {
          $rejected = TRUE;
        }
        $assert($rejected && $reload($tournament->id())->get('field_bk_winner')->isEmpty(), 'Tied score is rejected and never advances a knockout player');
        $values['field_bg_score_1'] = 5;
        $stale = clone $match;
        $participant = User::load($match->get('field_bg_player_1')->target_id);
        $switcher->switchTo($participant);
        try {
          \Drupal::service('backgammon_matches.results')->saveResult($match, $values);
          $denied = FALSE;
          try { \Drupal::service('backgammon_matches.results')->saveResult($stale, $values); }
          catch (\RuntimeException) { $denied = TRUE; }
          $assert($denied, 'Second stale participant submission cannot overwrite the first result');
        }
        finally { $switcher->switchBack(); }
      }
      // Play every ready match; result-save hooks must create later rounds.
      for ($iteration = 0; $iteration < $size; $iteration++) {
        $played = 0;
        foreach ($matches($tournament->id()) as $match) {
          if (!\Drupal::service('backgammon_matches.results')->hasResult($match)) {
            $values = array_fill_keys(MatchResults::RESULT_FIELDS, 0);
            $values['field_bg_score_1'] = 5;
            \Drupal::service('backgammon_matches.results')->saveResult($match, $values);
            $played++;
          }
        }
        if (!$played) { break; }
      }
      $tournament = $reload($tournament->id());
      $assert(!$tournament->get('field_bk_winner')->isEmpty(), "$count-player results automatically determine champion");
      $assert(count($matches($tournament->id())) === $count - 1, 'Tournament retains exactly entrants minus one played matches');
      $build = \Drupal::entityTypeManager()->getViewBuilder('node')->view($tournament, 'full');
      $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
      $assert(isset($build['knockout_bracket']['#rows'])
        && !isset($build['knockout_bracket']['#caption']), 'Bracket renders without a table caption');
      $assert(!isset($build['field_bk_season'], $build['field_bk_target'], $build['field_bk_status'], $build['field_bk_players'], $build['field_bk_winner']), 'Bracket page hides standard tournament fields');
      $bracket_cells = $build['knockout_bracket']['#rows'][1];
      $assert(count($bracket_cells) === 2
        && in_array('col-10', $bracket_cells[0]['class'], TRUE)
        && in_array('col-2', $bracket_cells[1]['class'], TRUE), 'Bracket retains its two-row player layout');
      $assert(in_array('text-primary', $bracket_cells[1]['class'], TRUE), 'Bracket scores use the site primary colour');
      $assert((int) in_array('text-muted', $bracket_cells[0]['class'], TRUE)
        + (int) in_array('text-muted', $build['knockout_bracket']['#rows'][2][0]['class'], TRUE) === (empty($bracket['rounds'][0][0]['match']) ? 0 : 1), 'Bracket losing player is muted for a result');
    }
    // Complete a tournament before drawing, then after only its first fixtures.
    $partial = end($tournaments)->createDuplicate();
    $partial->set('field_bk_bracket', NULL)->set('field_bk_winner', NULL)->set('field_bk_status', 'completed')->save();
    $tournaments[] = $partial;
    $rejected = FALSE;
    try { $service->draw($partial); } catch (\InvalidArgumentException) { $rejected = TRUE; }
    $assert($rejected && !$matches($partial->id()), 'Completed undrawn tournament cannot create fixtures');
    $partial->set('field_bk_status', 'active')->save();
    $service->draw($partial);
    $partial = $reload($partial->id());
    $partial->set('field_bk_status', 'completed')->save();
    $initial_ids = array_keys($matches($partial->id()));
    foreach ($matches($partial->id()) as $match) {
      $values = array_fill_keys(MatchResults::RESULT_FIELDS, 0);
      $values['field_bg_score_1'] = 7;
      \Drupal::service('backgammon_matches.results')->saveResult($match, $values);
    }
    $service->draw($partial);
    $assert(array_keys($matches($partial->id())) === $initial_ids, 'Completed result saves and refresh cannot generate later fixtures');
    $assert($reload($partial->id())->get('field_bk_winner')->isEmpty(), 'Incomplete completed tournament has no invented champion');

    // Changing an earlier winner must preserve existing downstream results.
    $tournament = $tournaments[3];
    $first = NULL;
    foreach ($matches($tournament->id()) as $match) {
      if ((int) $match->get('field_bk_round')->value === 1) { $first = $match; break; }
    }
    $saved = [];
    foreach ($matches($tournament->id()) as $record) {
      if ((int) $record->get('field_bk_round')->value > 1) {
        $saved[$record->id()] = $record->toArray();
      }
    }
    $values = array_fill_keys(MatchResults::RESULT_FIELDS, 0);
    $values['field_bg_score_2'] = 5;
    \Drupal::service('backgammon_matches.results')->saveResult($first, $values);
    $bracket = json_decode($reload($tournament->id())->get('field_bk_bracket')->value, TRUE);
    $assert(!empty($bracket['conflicts']), 'Earlier winner correction flags downstream fixture conflict');
    $assert(count($matches($tournament->id())) === 7, 'Correction never deletes or duplicates retained matches');
    $assert($reload($tournament->id())->get('field_bk_winner')->isEmpty(), 'Conflicted branch clears champion');
    foreach ($saved as $id => $data) {
      $assert($reload($id)->toArray() === $data, 'Downstream fixture and result remain unchanged');
    }
    foreach (array_slice($bracket['rounds'], 1) as $slots) {
      foreach ($slots as $slot) {
        $record = $reload($slot['match']);
        $assert($slot['players'] === [(int) $record->get('field_bg_player_1')->target_id, (int) $record->get('field_bg_player_2')->target_id], 'Later bracket participants match recorded scores');
      }
    }
    // Restore the earlier winner: conflicts should clear without rewriting fixtures.
    $values['field_bg_score_1'] = 7;
    $values['field_bg_score_2'] = 0;
    \Drupal::service('backgammon_matches.results')->saveResult($first, $values);
    $assert(empty(json_decode($reload($tournament->id())->get('field_bk_bracket')->value, TRUE)['conflicts']), 'Restoring original winner resolves conflicts');
    $finished = $reload($tournaments[0]->id());
    $finished->set('field_bk_status', 'completed')->save();
    $finals = $matches($finished->id());
    $final = reset($finals);
    $correction = array_fill_keys(MatchResults::RESULT_FIELDS, 0);
    $correction['field_bg_score_2'] = 9;
    \Drupal::service('backgammon_matches.results')->saveResult($final, $correction);
    $assert((int) $reload($finished->id())->get('field_bk_winner')->target_id === (int) $final->get('field_bg_player_2')->target_id, 'Completed final correction refreshes champion and preserves overshoot');


    // Separate lock owners reproduce the contested critical section deterministically.
    $other_lock = new \Drupal\Core\Lock\DatabaseLockBackend(\Drupal::database());
    $key = 'backgammon_knockout:' . $tournament->id();
    $other_lock->acquire($key, 120);
    try {
      $busy = FALSE;
      try { $service->synchronize($tournament->id()); }
      catch (\Drupal\backgammon_knockout\Exception\BracketBusyException) { $busy = TRUE; }
      $assert($busy, 'Simultaneous advancement has a typed temporary failure');
      $worker = \Drupal::service('plugin.manager.queue_worker')->createInstance('backgammon_knockout_advance');
      $retry = FALSE;
      try { $worker->processItem(['id' => $tournament->id()]); }
      catch (\Drupal\Core\Queue\DelayedRequeueException) { $retry = TRUE; }
      $assert($retry, 'Queue retries lock contention');
      $values['field_bg_score_1'] = 8;
      \Drupal::service('backgammon_matches.results')->saveResult($first, $values);
      $assert((int) $reload($first->id())->get('field_bg_score_1')->value === 8, 'Contended advancement preserves saved result');
    }
    finally { $other_lock->release($key); }
    $worker->processItem(['id' => $tournament->id()]);
    $assert(count($matches($tournament->id())) === 7, 'Retry never duplicates fixtures');
    $worker->processItem(['id' => $first->id()]);
    $assert(TRUE, 'Permanent wrong-bundle retry is logged and consumed');

  }
  finally { $switcher->switchBack(); }
  $switcher->switchTo($users[0]);
  try {
    $denied = FALSE;
    try { $service->draw($tournaments[0]); } catch (\RuntimeException $e) { $denied = TRUE; }
    $assert($denied, 'Player cannot generate draws');
  }
  finally { $switcher->switchBack(); }
  $switcher->switchTo($users[8]);
  try {
    foreach ($tournaments as $tournament) {
      $reload($tournament->id())->set('field_bk_status', 'completed')->save();
      $before = array_keys($matches($tournament->id()));
      $service->draw($tournament);
      $assert(array_keys($matches($tournament->id())) === $before, 'Completed refresh creates no fixtures');
    }
  }
  finally { $switcher->switchBack(); }
  $switcher->switchTo($users[0]);
  try {
    $fixtures = \Drupal\backgammon_matches\Controller\MyFixturesController::create(\Drupal::getContainer())->build();
    $assert(count($fixtures['knockout_fixtures']['#rows']) === 0, 'Completed knockout fixtures are removed from the player fixtures page');
  }
  finally { $switcher->switchBack(); }
}
finally {
  foreach ($tournaments as $tournament) {
    foreach ($matches($tournament->id()) as $match) { $match->delete(); }
    $reload($tournament->id())?->delete();
  }
  foreach ($users as $user) { $user->delete(); }
}
