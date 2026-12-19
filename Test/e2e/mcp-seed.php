<?php
// Fixture for mcp.sh: two projects with a task due this week, and people on one or both. Prints JSON.
require '/var/www/app/app/common.php';

date_default_timezone_set('America/New_York');
$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$out = ['projects' => [], 'tasks' => [], 'users' => [], 'tokens' => []];
foreach (['One' => '2031-07-14 23:30', 'Two' => '2031-07-15 09:00'] as $name => $due) {
    $project = $out['projects'][] = (int) $container['projectModel']->create(['name' => $name]);
    $out['tasks'][] = (int) $container['taskCreationModel']->create([
        'project_id' => $project, 'title' => 'Due in ' . $name, 'description' => 'Private words', 'date_due' => strtotime($due),
    ]);
}
foreach (['both' => $out['projects'], 'one' => [$out['projects'][0]], 'stranger' => []] as $name => $projects) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'password' => $password, 'timezone' => 'America/New_York']);
    foreach ($projects as $project) {
        $container['projectUserRoleModel']->addUser($project, $id, 'project-member');
    }
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name . ':' . $tokens->issue($id, 'live', 'write', null)['token'];
}
$out['tokens']['reader'] = 'both:' . $tokens->issue($out['users']['both']['id'], 'read', 'read', null)['token'];
echo json_encode($out);
