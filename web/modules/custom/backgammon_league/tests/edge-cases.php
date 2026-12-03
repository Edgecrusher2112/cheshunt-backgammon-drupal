<?php

/**
 * @file
 * Integration regressions. Run with drush php:script against a local test site.
 */

use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;

$service = \Drupal::service('backgammon_league.seasons');
$storage = \Drupal::entityTypeManager()->getStorage('node');
$switcher = \Drupal::service('account_switcher');
$users = [];
$seasons = [];
$matches = [];
$assert = static function (bool $condition, string $message): void {
  if (!$condition) {
    throw new \RuntimeException($message);
  }
  echo "PASS: $message\n";
};
$reload = static function ($entity) use ($storage) {
  $storage->resetCache([$entity->id()]);
  return $storage->load($entity->id());
};
try {
  foreach (['league_player', 'league_player', 'league_player', 'league_admin'] as $role) {
    $user = User::create(['name' => 'league_edge_' . uniqid(), 'status' => 1]);
    $user->addRole($role)->save();
    $users[] = $user;
  }
  $switcher->switchTo($users[3]);
  try {
    for ($i = 0; $i < 2; $i++) {
      $season = Node::create([
        'type' => 'backgammon_season', 'status' => 1,
        'field_bl_division' => 1, 'field_bl_season' => 900 + $i,
        'field_bl_start' => '2026-01-01', 'field_bl_end' => '2026-12-31',
        'field_bl_meetings' => 1, 'field_bl_matches_per_week' => 2,
        'field_bl_target' => 5, 'field_bl_status' => 'completed',
        'field_bl_players' => [$users[0]->id(), $users[1]->id()],
      ]);
      $season->save();
      $seasons[] = $season;
    }
    $match = Node::create([
      'type' => 'backgammon_match', 'status' => 1,
      'field_bg_player_1' => $users[0]->id(), 'field_bg_player_2' => $users[1]->id(),
      'field_bg_target' => 5, 'field_bg_score_1' => 7, 'field_bg_score_2' => 0,
      'field_bl_season_ref' => $seasons[0]->id(),
    ]);
    $match->save();
    $matches[] = $match;
    $assert((int) $reload($seasons[0])->get('field_bl_winner')->target_id === (int) $users[0]->id(), 'Insert refreshes completed-season winner');
    $cache = \Drupal::cache('data');
    $tag = 'backgammon_league:season:' . $seasons[0]->id();
    $cid = 'league-edge-' . uniqid();
    $cache->set($cid, 'old', -1, [$tag]);
    $other_cid = 'league-edge-unrelated-' . uniqid();
    $cache->set($other_cid, 'keep', -1, ['backgammon_league:season:' . $seasons[1]->id()]);
    $assert((bool) $cache->get($cid), 'Tagged cache entry is stored before invalidation');
    $match->set('field_bg_score_1', 0)->set('field_bg_score_2', 5)->save();
    $assert(!$cache->get($cid), 'Result change invalidates season display cache');
    $assert((bool) $cache->get($other_cid), 'Unrelated season cache remains valid');
    $cache->delete($other_cid);
    $assert((int) $reload($seasons[0])->get('field_bl_runner_up')->target_id === (int) $users[0]->id(), 'Update refreshes runner-up');
    $assert((int) $reload($seasons[0])->get('field_bl_winner')->target_id === (int) $users[1]->id(), 'Update refreshes winner');
    $match->set('field_bl_season_ref', $seasons[1]->id())->save();
    $assert($reload($seasons[0])->get('field_bl_winner')->isEmpty(), 'Reassignment clears old-season winner');
    $assert((int) $reload($seasons[1])->get('field_bl_winner')->target_id === (int) $users[1]->id(), 'Reassignment refreshes new-season winner');
    $match->set('field_bl_season_ref', NULL)->save();
    $assert($reload($seasons[1])->get('field_bl_winner')->isEmpty(), 'Removing season reference refreshes former season');
    $match->set('field_bl_season_ref', $seasons[0]->id())->save();
    $match->delete();
    $matches = [];
    $assert($reload($seasons[0])->get('field_bl_winner')->isEmpty(), 'Delete refreshes completed-season winner');
    $season = $reload($seasons[0]);
    $season->set('field_bl_players', [$users[0]->id()])->save();
    $assert(count($season->get('field_bl_players')) === 2, 'Completed season retains participants without fixtures');
    $season->set('field_bl_status', 'active')->save();
    $assert($service->generate($season) === 1, 'Initial fixtures generated');
    $old = array_keys($service->matches($season));
    $scored = $storage->load(reset($old));
    $scored->set('field_bg_score_1', 7)->set('field_bg_score_2', 0)->save();
    $season->set('field_bl_players', [$users[2]->id(), $users[1]->id(), $users[0]->id()])->save();
    $assert($service->generate($season) === 2, 'Added player creates only missing meetings');
    $assert(array_slice(array_keys($service->matches($season)), 0, 1) === $old, 'Existing fixture order and IDs stay unchanged');
    $assert($service->generate($season) === 0, 'Repeated update creates no duplicates');
    $assert((int) $reload($scored)->get('field_bg_score_1')->value === 7, 'Additional generation preserves overshoot results');
    $season->set('field_bl_meetings', 4)->save();
    $assert($service->generate($season) === 9, 'Four meetings add exactly the missing fixtures');
    $season->set('field_bl_meetings', 1)->set('field_bl_players', [$users[0]->id(), $users[1]->id()])->save();
    $assert($service->generate($season) === 0 && count($service->matches($season)) === 12, 'Reduced meetings and participants retain historical fixtures');
    $assert(count($service->standings($season)) === 3, 'Former participant remains in standings through retained fixtures');
    $season->set('field_bl_players', [$users[0]->id(), $users[0]->id()])->save();
    $rejected = FALSE;
    try {
      $service->generate($season);
    }
    catch (\InvalidArgumentException) {
      $rejected = TRUE;
    }
    $assert($rejected && count($service->matches($season)) === 12, 'Duplicate participants rejected without fixture changes');
    $season->set('field_bl_players', [$users[0]->id(), $users[1]->id()])->save();
    $fixtures = $service->matches($season);
    $broken = reset($fixtures);
    $broken->set('field_bg_player_2', $broken->get('field_bg_player_1')->target_id)->save();
    $rejected = FALSE;
    try {
      $service->generate($season);
    }
    catch (\InvalidArgumentException) {
      $rejected = TRUE;
    }
    $assert($rejected && count($service->matches($season)) === 12, 'Malformed existing fixture prevents generation');
  }
  finally {
    $switcher->switchBack();
  }
}
finally {
  foreach ($matches as $match) {
    $match->delete();
  }
  foreach ($seasons as $season) {
    foreach ($service->matches($season) as $match) {
      $match->delete();
    }
    $season->delete();
  }
  foreach ($users as $user) {
    $user->delete();
  }
}
