<?php

/**
 * Restrict Paths - a module for webtrees 2.2
 *
 * If a member, editor or moderator has not signed in for a given number of
 * months, set their "Restrict to immediate family" option to a given number
 * of relationship steps.
 *
 * There is no need for a cron job.  The check runs once a day, during an
 * ordinary page request - and also when a user signs in, before webtrees
 * records the new sign-in time.
 *
 * Licence: GNU General Public License, version 3 or later.
 */

declare(strict_types=1);

namespace RestrictPathsModule;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Http\RequestHandlers\LoginAction;
use Fisharebest\Webtrees\Http\RequestHandlers\PasswordResetAction;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Log;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\View;
use Illuminate\Support\Collection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

use function array_filter;
use function count;
use function explode;
use function in_array;
use function is_string;
use function max;
use function redirect;
use function time;

class RestrictPathsModule extends AbstractModule implements ModuleCustomInterface, ModuleConfigInterface, MiddlewareInterface
{
    use ModuleConfigTrait;
    use ModuleCustomTrait;

    // Managers and administrators are not affected by relationship privacy.
    private const array ROLES = [
        UserInterface::ROLE_MEMBER,
        UserInterface::ROLE_EDITOR,
        UserInterface::ROLE_MODERATOR,
    ];

    // Module settings.
    private const string SETTING_ACTIVE     = 'active';
    private const string SETTING_MONTHS     = 'months';
    private const string SETTING_LEVELS     = 'levels';
    private const string SETTING_LAST_CHECK = 'last_check';
    // Store the trees to leave out, so that new trees are included automatically.
    private const string SETTING_EXCLUDED   = 'excluded_trees';

    private const int DEFAULT_MONTHS = 12;
    private const int DEFAULT_LEVELS = 2;
    private const int MAX_MONTHS     = 120;
    // The same maximum as the webtrees user-administration page.
    private const int MAX_LEVELS     = 10;

    private const int CHECK_INTERVAL = 86400;

    // User/tree setting.  Records the period of absence which was last dealt with, so
    // that an administrator can relax the restriction without it being put back again.
    private const string PREF_HANDLED = 'RESTRICT_PATHS_HANDLED';

    // What will the next check do with this user?
    public const string STATUS_ACTIVE     = 'active';
    public const string STATUS_RESTRICT   = 'restrict';
    public const string STATUS_RESTRICTED = 'restricted';
    public const string STATUS_EXCEPTION  = 'exception';
    public const string STATUS_NOT_LINKED = 'not-linked';
    public const string STATUS_EXCLUDED   = 'excluded';

    public function __construct(private readonly UserService $user_service)
    {
    }

    public function title(): string
    {
        return I18N::translate('Restrict paths');
    }

    public function description(): string
    {
        return I18N::translate('Restrict users to their immediate family when they have not signed in for a number of months.');
    }

    public function customModuleAuthorName(): string
    {
        return 'Claude';
    }

    public function customModuleVersion(): string
    {
        return '1.1.1';
    }

    public function customModuleSupportUrl(): string
    {
        return 'https://github.com/SteveEngelking/webtrees-restrict-paths';
    }

    public function resourcesFolder(): string
    {
        return __DIR__ . '/resources/';
    }

    /**
     * @return array<string,string>
     */
    public function customTranslations(string $language): array
    {
        return $language === 'de' ? require $this->resourcesFolder() . 'lang/de.php' : [];
    }

    public function boot(): void
    {
        View::registerNamespace($this->name(), $this->resourcesFolder() . 'views/');
    }

    /**
     * webtrees runs this for every request, just before the page itself.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            if ($this->isActive()) {
                // A user who is signing in must be checked before their sign-in time is updated.
                $user = $this->userSigningIn($request);

                if ($user instanceof UserInterface) {
                    $this->restrictUsers(new Collection([$user]));
                }

                if (time() - (int) $this->getPreference(self::SETTING_LAST_CHECK) >= self::CHECK_INTERVAL) {
                    $this->setPreference(self::SETTING_LAST_CHECK, (string) time());
                    $this->restrictUsers($this->user_service->all());
                }
            }
        } catch (Throwable $ex) {
            // A problem here must not stop visitors from using the site.
            Log::addErrorLog($this->name() . ': ' . $ex->getMessage());
        }

        return $handler->handle($request);
    }

    public function getAdminAction(): ResponseInterface
    {
        $this->layout = 'layouts/administration';

        return $this->viewResponse($this->name() . '::config', [
            'active'     => $this->isActive(),
            'excluded'   => $this->excludedTrees(),
            'last_check' => (int) $this->getPreference(self::SETTING_LAST_CHECK),
            'levels'     => $this->levels(),
            'max_levels' => self::MAX_LEVELS,
            'max_months' => self::MAX_MONTHS,
            'months'     => $this->months(),
            'rows'       => $this->examine($this->user_service->all()),
            'title'      => $this->title(),
            'trees'      => $this->allTrees(),
        ]);
    }

    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $active = Validator::parsedBody($request)->boolean('active', false);
        $months = Validator::parsedBody($request)->isBetween(1, self::MAX_MONTHS)->integer('months');
        $levels = Validator::parsedBody($request)->isBetween(1, self::MAX_LEVELS)->integer('levels');
        $trees  = Validator::parsedBody($request)->array('trees');

        $excluded = $this->allTrees()
            ->map(static fn (Tree $tree): string => (string) $tree->id())
            ->reject(static fn (string $id): bool => in_array($id, $trees, true));

        $this->setPreference(self::SETTING_ACTIVE, $active ? '1' : '0');
        $this->setPreference(self::SETTING_MONTHS, (string) $months);
        $this->setPreference(self::SETTING_LEVELS, (string) $levels);

        // Browsers do not send unticked boxes.  If the form came from an older version of this
        // page, without any tree boxes, then leave the selection of trees unchanged.
        if (Validator::parsedBody($request)->boolean('has_trees', false)) {
            $this->setPreference(self::SETTING_EXCLUDED, $excluded->implode(','));
        }

        FlashMessages::addMessage(I18N::translate('The preferences for the module “%s” have been updated.', $this->title()), 'success');

        if ($active) {
            $this->setPreference(self::SETTING_LAST_CHECK, (string) time());
            $count = $this->restrictUsers($this->user_service->all());
            FlashMessages::addMessage(I18N::translate('Number of restrictions changed: %s', I18N::number($count)), 'info');
        }

        return redirect($this->getConfigLink());
    }

    // A new module is enabled as soon as it is copied to the server.
    // Do nothing until an administrator has chosen the settings.
    private function isActive(): bool
    {
        return $this->getPreference(self::SETTING_ACTIVE) === '1';
    }

    private function months(): int
    {
        return (int) $this->getPreference(self::SETTING_MONTHS, (string) self::DEFAULT_MONTHS);
    }

    private function levels(): int
    {
        return (int) $this->getPreference(self::SETTING_LEVELS, (string) self::DEFAULT_LEVELS);
    }

    /**
     * @return list<string>
     */
    private function excludedTrees(): array
    {
        return explode(',', $this->getPreference(self::SETTING_EXCLUDED));
    }

    private function userSigningIn(ServerRequestInterface $request): UserInterface|null
    {
        if ($request->getMethod() !== 'POST') {
            return null;
        }

        $route = Validator::attributes($request)->route()->name;

        if ($route === LoginAction::class) {
            $username = ((array) $request->getParsedBody())['username'] ?? '';

            return is_string($username) && $username !== '' ? $this->user_service->findByIdentifier($username) : null;
        }

        // Setting a new password also signs the user in.
        if ($route === PasswordResetAction::class) {
            return $this->user_service->findByToken((string) $request->getAttribute('token'));
        }

        return null;
    }

    /**
     * All the trees.  Note that TreeService::all() omits private trees when
     * the check is triggered by a visitor who cannot see them.
     *
     * @return Collection<int,Tree>
     */
    private function allTrees(): Collection
    {
        return DB::table('gedcom')
            ->where('gedcom_id', '>', 0)
            ->orderBy('sort_order')
            ->orderBy('title')
            ->get()
            ->map(Tree::fromDB(...));
    }

    /**
     * Decide what to do for every member, editor and moderator of every tree.
     *
     * @param Collection<int,covariant UserInterface> $users
     *
     * @return list<array{user:UserInterface,tree:Tree,role:string,last_active:int,path_length:int,status:string}>
     */
    private function examine(Collection $users): array
    {
        $trees   = $this->allTrees();
        $levels  = $this->levels();
        $exclude = $this->excludedTrees();
        $cutoff  = Registry::timestampFactory()->now()->subtractMonths($this->months())->timestamp();
        $rows    = [];

        foreach ($users as $user) {
            if (Auth::isAdmin($user)) {
                continue;
            }

            // If the user has never signed in, then count from when the account was created.
            $last_active = max(
                (int) $user->getPreference(UserInterface::PREF_TIMESTAMP_ACTIVE),
                (int) $user->getPreference(UserInterface::PREF_TIMESTAMP_REGISTERED)
            );

            foreach ($trees as $tree) {
                $role = $tree->getUserPreference($user, UserInterface::PREF_TREE_ROLE);

                if (!in_array($role, self::ROLES, true)) {
                    continue;
                }

                // Zero means "no restriction".
                $path_length = (int) $tree->getUserPreference($user, UserInterface::PREF_TREE_PATH_LENGTH);
                $is_limited  = $path_length > 0 && $path_length <= $levels;

                if (in_array((string) $tree->id(), $exclude, true)) {
                    $status = self::STATUS_EXCLUDED;
                } elseif (!$this->isLinked($user, $tree)) {
                    $status = self::STATUS_NOT_LINKED;
                } elseif ($last_active >= $cutoff) {
                    $status = self::STATUS_ACTIVE;
                } elseif ($is_limited) {
                    $status = self::STATUS_RESTRICTED;
                } elseif ($tree->getUserPreference($user, self::PREF_HANDLED) === $last_active . ':' . $levels) {
                    $status = self::STATUS_EXCEPTION;
                } else {
                    $status = self::STATUS_RESTRICT;
                }

                $rows[] = [
                    'user'        => $user,
                    'tree'        => $tree,
                    'role'        => $role,
                    'last_active' => $last_active,
                    'path_length' => $path_length,
                    'status'      => $status,
                ];
            }
        }

        return $rows;
    }

    /**
     * webtrees ignores the path length if the user is not linked to an individual that exists.
     */
    private function isLinked(UserInterface $user, Tree $tree): bool
    {
        $xref = $tree->getUserPreference($user, UserInterface::PREF_TREE_ACCOUNT_XREF);

        return $xref !== '' && Registry::individualFactory()->make($xref, $tree) instanceof Individual;
    }

    /**
     * @param Collection<int,covariant UserInterface> $users
     *
     * @return int The number of restrictions that were changed
     */
    private function restrictUsers(Collection $users): int
    {
        $levels = $this->levels();
        $rows   = $this->examine($users);

        foreach ($rows as $row) {
            if ($row['status'] === self::STATUS_RESTRICT) {
                $this->saveUserTreeSetting($row['user'], $row['tree'], UserInterface::PREF_TREE_PATH_LENGTH, (string) $levels);

                Log::addConfigurationLog(
                    'Restrict paths: user "' . $row['user']->userName() . '" has not signed in for ' . $this->months() . ' months. ' .
                    'RELATIONSHIP_PATH_LENGTH changed from "' . $row['path_length'] . '" to "' . $levels . '"',
                    $row['tree']
                );
            }

            if ($row['status'] === self::STATUS_RESTRICT || $row['status'] === self::STATUS_RESTRICTED) {
                $this->saveUserTreeSetting($row['user'], $row['tree'], self::PREF_HANDLED, $row['last_active'] . ':' . $levels);
            }
        }

        return count(array_filter($rows, static fn (array $row): bool => $row['status'] === self::STATUS_RESTRICT));
    }

    /**
     * Tree::setUserPreference() would write extra entries to the site log.
     */
    private function saveUserTreeSetting(UserInterface $user, Tree $tree, string $name, string $value): void
    {
        DB::table('user_gedcom_setting')->updateOrInsert([
            'gedcom_id'    => $tree->id(),
            'user_id'      => $user->id(),
            'setting_name' => $name,
        ], [
            'setting_value' => $value,
        ]);
    }
}
