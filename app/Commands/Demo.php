<?php

namespace App\Commands;

use App\Libraries\Demo\DemoSite;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Fills an empty site with a demo of HyperCMS, made with the Pages module. It makes the models the module needs, a stylesheet in
 * the media library, a header and a footer, six pages, the settings of the site and a short note on each module, which the meta
 * tag of the modules page reads. It refuses a site whose page model already holds entries.
 */
class Demo extends BaseCommand
{
    protected $group       = 'Hyper';
    protected $name        = 'hyper:demo';
    protected $description = 'Fill an empty site with a demo website made with the Pages module.';
    protected $usage       = 'hyper:demo [--refresh] [--user <username or id>] [--yes]';
    protected $options     = [
        '--refresh' => 'Write the demo over a site that was seeded before, and make whatever is missing, instead of refusing it.',
        '--user' => 'The person the new models and entries are recorded as made by. The first superadmin when it is left out.',
        '--yes'  => 'Do not ask before writing to the database.',
    ];

    public function run(array $params)
    {
        try {
            $userId = $this->userId($params['user'] ?? CLI::getOption('user'));
            $site   = new DemoSite(service('modules'), service('modelStore'), service('entryStore'), service('files'), $userId);

            $refresh = array_key_exists('refresh', $params) || CLI::getOption('refresh') !== null;
            if (! $refresh && $site->existingPages() > 0) {
                CLI::error('The page model already holds entries, so the demo would sit beside them. Use a database with no pages, or add --refresh to write the demo over the one that is there.');

                return EXIT_ERROR;
            }

            $database = db_connect()->getDatabase();
            $action   = $refresh ? 'Write the demo site over the pages of' : 'Write the demo site into';
            if (! array_key_exists('yes', $params) && CLI::getOption('yes') === null && CLI::prompt("{$action} the database '{$database}'?", ['y', 'n']) !== 'y') {
                CLI::write('Nothing was written.');

                return EXIT_SUCCESS;
            }

            foreach ($refresh ? $site->refresh() : $site->seed() as $line) {
                CLI::write('  ' . $line, 'green');
            }

            // Fields that a page is found by are indexed in the background, and one pass finishes that now.
            $this->call('hyper:tick');
        } catch (Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        CLI::newLine();
        CLI::write('Done. Open the site at its address, and choose Open with editor on any page in the admin.', 'yellow');

        return EXIT_SUCCESS;
    }

    /**
     * The id of the person named, or of the first superadmin.
     */
    private function userId(mixed $who): int
    {
        $db = db_connect();
        if (is_string($who) && $who !== '') {
            $row = ctype_digit($who)
                ? $db->table('users')->where('id', (int) $who)->get()->getRowArray()
                : $db->table('users')->where('username', $who)->get()->getRowArray();
            if (! is_array($row)) {
                throw new \RuntimeException("No user is named '{$who}'.");
            }

            return (int) $row['id'];
        }

        $row = $db->table('auth_groups_users')->select('user_id')->where('group', 'superadmin')->orderBy('user_id')->get(1)->getRowArray();
        if (! is_array($row)) {
            throw new \RuntimeException('There is no superadmin yet. Make one with hyper:user, or name a user with --user.');
        }

        return (int) $row['user_id'];
    }
}
