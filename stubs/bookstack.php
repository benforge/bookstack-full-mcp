<?php

/*
 * Signatures of the BookStack v26.12.1 classes that the module uses. The host
 * provides the real classes. PHPStan reads this file only to know them.
 * https://github.com/BookStackApp/BookStack/tree/v26.12.1/app
 */

namespace BookStack\Permissions {
    enum Permission: string
    {
        case AccessApi = 'access-api';
        case BookCreateAll = 'book-create-all';
        case BookUpdate = 'book-update';
        case BookshelfCreateAll = 'bookshelf-create-all';
        case BookshelfUpdate = 'bookshelf-update';
        case RestrictionsManageAll = 'restrictions-manage-all';
        case RestrictionsManageOwn = 'restrictions-manage-own';
        case UsersManage = 'users-manage';
    }

    class PermissionsRepo
    {
        /** @param array<string, mixed> $roleData */
        public function saveNewRole(array $roleData): \BookStack\Users\Models\Role
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        /** @param array<string, mixed> $roleData */
        public function updateRole(int $roleId, array $roleData): \BookStack\Users\Models\Role
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        public function deleteRole(int $roleId, int $migrateRoleId = 0): void
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }
}

namespace BookStack\App {
    class Model extends \Illuminate\Database\Eloquent\Model
    {
    }
}

namespace BookStack\Users\Models {
    use BookStack\App\Model;
    use BookStack\Permissions\Permission;
    use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;

    /**
     * @property int $id
     * @property string $name
     */
    class User extends Model implements AuthenticatableContract, \BookStack\Activity\Models\Loggable
    {
        use \Illuminate\Auth\Authenticatable;

        public function logDescriptor(): string
        {
            return '';
        }

        public function can(string|Permission $permission): bool
        {
            return false;
        }

        public function hasAppAccess(): bool
        {
            return false;
        }

        public function isGuest(): bool
        {
            return false;
        }
    }

    interface OwnableInterface {}

    /**
     * @property int $id
     * @property string $display_name
     */
    class Role extends Model implements \BookStack\Activity\Models\Loggable
    {
        public function logDescriptor(): string
        {
            return '';
        }
    }
}

namespace BookStack\Users {
    use BookStack\Users\Models\User;

    class UserRepo
    {
        /** @param array<string, mixed> $data */
        public function createWithoutActivity(array $data, bool $emailConfirmed = false): User
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        /** @param array<string, mixed> $data */
        public function updateWithoutActivity(User $user, array $data, bool $manageUsersAllowed): User
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        public function destroy(User $user, ?int $newOwnerId = null): void
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }
}

namespace BookStack\Entities\Models {
    use BookStack\App\Model;

    /** @property int $id */
    abstract class Entity extends Model implements \BookStack\Users\Models\OwnableInterface
    {
        public function getUrl(string $path = ''): string
        {
            return '';
        }

        public function rebuildPermissions(): void {}
    }

    class Book extends Entity {}

    class Bookshelf extends Entity {}

    class Chapter extends Entity {}

    /** @property bool $draft */
    class Page extends Entity {}
}

namespace BookStack\Uploads {
    use BookStack\App\Model;
    use Illuminate\Database\Eloquent\Builder;

    class ImageService
    {
        public function saveNew(string $imageName, string $imageData, string $type, int $uploadedTo = 0): Image
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    /**
     * @property int $id
     * @property string $type
     * @property int|null $uploaded_to
     */
    class Image extends Model {}

    class Attachment extends Model
    {
        /** @return Builder<Attachment> */
        public static function visible(): Builder
        {
            return self::query();
        }
    }

    class AttachmentService
    {
        public function getAttachmentFileSize(Attachment $attachment): int
        {
            return 0;
        }
    }

    class ImageResizer
    {
        public function resizeImageData(string $imageData, ?int $width, ?int $height, bool $keepRatio, ?string $format = null): string
        {
            return $imageData;
        }
    }
}

namespace BookStack\Entities\Queries {
    use BookStack\Entities\Models\Book;
    use BookStack\Entities\Models\Bookshelf;
    use BookStack\Entities\Models\Chapter;
    use BookStack\Entities\Models\Page;

    class EntityQueries
    {
        /** @return \Illuminate\Database\Eloquent\Builder<\BookStack\Entities\Models\Entity> */
        public function visibleForListForType(string $entityType): \Illuminate\Database\Eloquent\Builder
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class BookQueries
    {
        public function findVisibleById(int $id): ?Book
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        public function findVisibleByIdOrFail(int $id): Book
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class BookshelfQueries
    {
        public function findVisibleById(int $id): ?Bookshelf
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class ChapterQueries
    {
        public function findVisibleByIdOrFail(int $id): Chapter
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class PageQueries
    {
        public function findVisibleByIdOrFail(int $id): Page
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }
}

namespace BookStack\Entities\Repos {
    use BookStack\Entities\Models\Entity;
    use BookStack\Entities\Models\Page;

    class PageRepo
    {
        public function getNewDraftPage(Entity $parent): Page
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        /** @param array<string, mixed> $input */
        public function publishDraft(Page $draft, array $input): Page
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        /** @param array<string, mixed> $input */
        public function update(Page $page, array $input): Page
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class BookRepo
    {
        /** @param array<string, mixed> $input */
        public function create(array $input): \BookStack\Entities\Models\Book
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class BookshelfRepo
    {
        /**
         * @param array<string, mixed> $input
         * @param list<int> $bookIds
         */
        public function create(array $input, array $bookIds): \BookStack\Entities\Models\Bookshelf
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class ChapterRepo
    {
        /** @param array<string, mixed> $input */
        public function create(array $input, \BookStack\Entities\Models\Book $parentBook): \BookStack\Entities\Models\Chapter
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }
}

namespace BookStack\Entities\Tools {
    use BookStack\Entities\Models\Entity;

    class TrashCan
    {
        public function destroyEntity(Entity $entity): int
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }
}

namespace BookStack\Entities\Tools\Markdown {
    class MarkdownToHtml
    {
        public function __construct(string $markdown) {}

        public function convert(): string
        {
            throw new \LogicException('The BookStack host provides this method.');
        }
    }

    class CustomStrikeThroughExtension implements \League\CommonMark\Extension\ExtensionInterface
    {
        public function register(\League\CommonMark\Environment\EnvironmentBuilderInterface $environment): void {}
    }

    class CustomListItemRenderer implements \League\CommonMark\Renderer\NodeRendererInterface
    {
        public function render(\League\CommonMark\Node\Node $node, \League\CommonMark\Renderer\ChildNodeRendererInterface $childRenderer) {}
    }
}

namespace BookStack\Access {
    use BookStack\Users\Models\User;

    class LoginService
    {
        public function awaitingEmailConfirmation(User $user): bool
        {
            return false;
        }
    }
}

namespace BookStack\Http\Middleware {
    class TrimStrings extends \Illuminate\Foundation\Http\Middleware\TrimStrings {}
}

namespace BookStack\Api {
    use Illuminate\Auth\GuardHelpers;
    use Illuminate\Contracts\Auth\Authenticatable;
    use Illuminate\Contracts\Auth\Guard;

    /** @property string $token_id */
    class ApiToken extends \BookStack\App\Model {}

    class ApiTokenGuard implements Guard
    {
        use GuardHelpers;

        public function user(): ?Authenticatable
        {
            return $this->user;
        }

        /**
         * @param array<string, mixed> $credentials
         */
        public function validate(array $credentials = []): bool
        {
            return false;
        }
    }
}

namespace BookStack\Activity {
    class ActivityType
    {
        const USER_DELETE = 'user_delete';
        const USER_UPDATE = 'user_update';
    }
}

namespace BookStack\Activity\Models {
    interface Loggable
    {
        public function logDescriptor(): string;
    }
}

namespace BookStack\Theming {
    class ThemeEvents
    {
        const ACTIVITY_LOGGED = 'activity_logged';
        const APP_BOOT = 'app_boot';
        const ROUTES_REGISTER_WEB_AUTH = 'routes_register_web_auth';
        const COMMONMARK_ENVIRONMENT_CONFIGURE = 'commonmark_environment_configure';
        const PAGE_CONTENT_PRE_STORE = 'page_content_pre_store';
    }
}

namespace BookStack\Facades {
    use BookStack\Activity\Models\Loggable;
    use Symfony\Component\Console\Command\Command;

    /**
     * The facade of BookStack\Activity\Tools\ActivityLogger.
     */
    class Activity
    {
        public static function add(string $type, string|Loggable $detail = ''): void
        {
        }
    }

    /**
     * The facade of BookStack\Theming\ThemeService. The host declares these
     * methods on the service.
     */
    class Theme
    {
        public static function dispatch(string $event, mixed ...$args): mixed
        {
            throw new \LogicException('The BookStack host provides this method.');
        }

        public static function listen(string $event, callable $action): void
        {
        }

        public static function registerCommand(Command $command): void
        {
        }
    }
}

namespace BookStack\Util {
    class HtmlDocument
    {
        public function __construct(string $partialHtml = '', int $loadOptions = 0) {}

        /** @return \DOMNodeList<\DOMNode> */
        public function getBodyChildren(): \DOMNodeList {}

        /** @return \DOMNodeList<\DOMNode> */
        public function queryXPath(string $expression): \DOMNodeList {}

        public function getBodyInnerHtml(): string {}

        public function getNodeOuterHtml(\DOMNode $node): string {}
    }

    class FilePathNormalizer
    {
        public static function normalize(string $path): string {}
    }
}

namespace BookStack\Http {
    abstract class ApiController
    {
        /** @return array<string, array<string, list<string|\Stringable|\Illuminate\Validation\Rules\Password>>> */
        abstract public function getValidationRules(): array;
    }
}

namespace {
    /** The helper of app/App/helpers.php that the controllers use for their rights checks. */
    function userCan(string|\BookStack\Permissions\Permission $permission, (\BookStack\App\Model&\BookStack\Users\Models\OwnableInterface)|null $ownable = null): bool
    {
        return false;
    }
}
