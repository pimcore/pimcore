<?php

declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Tests\Unit\Twig\Sandbox;

use ArrayIterator;
use ArrayObject;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Image;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore;
use Pimcore\Model\DataObject\ClassDefinition\Data\Consent;
use Pimcore\Model\DataObject\ClassDefinition\Data\Fieldcollections;
use Pimcore\Model\DataObject\ClassDefinition\Data\Input;
use Pimcore\Model\DataObject\ClassDefinition\Data\Localizedfields;
use Pimcore\Model\DataObject\ClassDefinition\Data\ManyToManyRelation;
use Pimcore\Model\DataObject\ClassDefinition\Data\Password;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\ObjectMetadata;
use Pimcore\Model\DataObject\Data\UrlSlug;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\DataObject\Listing as DataObjectListing;
use Pimcore\Model\Dependency;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable;
use Pimcore\Model\Document\Email;
use Pimcore\Model\Element\Editlock;
use Pimcore\Model\Element\Recyclebin;
use Pimcore\Model\Element\Tag;
use Pimcore\Model\Property;
use Pimcore\Model\Translation;
use Pimcore\Model\User;
use Pimcore\Navigation\Container as NavigationContainer;
use Pimcore\Navigation\Page\Url as NavigationUrl;
use Pimcore\Twig\Extension\Templating\HeadTitle;
use Pimcore\Twig\Extension\Templating\Placeholder\Container;
use Pimcore\Twig\Extension\Templating\Placeholder\ContainerService;
use Pimcore\Twig\Sandbox\SecurityPolicy;
use ReflectionClassConstant;
use stdClass;
use Symfony\Bridge\Twig\AppVariable;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\ServerBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Yaml\Yaml;
use Twig\Sandbox\SecurityNotAllowedFunctionError;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedPropertyError;

/**
 * @internal
 */
final class SecurityPolicyTest extends TestCase
{
    /**
     * The built-in denylists (blocked_classes/blocked_functions/hard_blocked_methods)
     * live entirely in bundles/CoreBundle/config/pimcore/default.yaml, not in
     * SecurityPolicy itself - read them from there so the "*ByDefault" tests below
     * exercise the actual shipped defaults instead of a duplicated PHP fixture.
     *
     * @return array{functions: string[], blocked_classes: string[], blocked_functions: string[], hard_blocked_methods: array<string, string[]>, hard_blocked_method_patterns: array<string, string[]>}
     */
    private static function defaultSandboxSecurityPolicyConfig(): array
    {
        static $config = null;

        if (null !== $config) {
            return $config;
        }

        $path = __DIR__ . '/../../../../bundles/CoreBundle/config/pimcore/default.yaml';
        $lines = file($path);

        // Isolate the `templating_engine` block by indentation rather than parsing the
        // whole file - default.yaml also contains an `!php/const` mapping key elsewhere
        // (Doctrine connection options) that Symfony\Yaml cannot parse as a plain value.
        $start = null;
        $end = count($lines);
        foreach ($lines as $i => $line) {
            if (null === $start && str_starts_with($line, '    templating_engine:')) {
                $start = $i;

                continue;
            }
            if (null !== $start && $i > $start && preg_match('/^ {4}\S/', $line)) {
                $end = $i;

                break;
            }
        }

        $fragment = implode('', array_map(
            static fn (string $line): string => str_starts_with($line, '    ') ? substr($line, 4) : $line,
            array_slice($lines, $start, $end - $start),
        ));

        $config = Yaml::parse($fragment)['templating_engine']['twig']['sandbox_security_policy'];

        return $config;
    }

    /**
     * A policy with the shipped `blocked_functions` default whose `functions` allowlist contains $function
     * in addition to the shipped one: asserting that a function is denied by such a policy proves that the
     * denylist is what stops it, not just the absence of an allowlist entry.
     */
    private static function defaultPolicyAllowing(string $function): SecurityPolicy
    {
        return new SecurityPolicy(
            allowedFunctions: [...self::defaultSandboxSecurityPolicyConfig()['functions'], $function],
            blockedFunctions: self::defaultSandboxSecurityPolicyConfig()['blocked_functions'],
        );
    }

    public function testBuiltInDenylistBlocksInfrastructureClassesByDefault(): void
    {
        $policy = new SecurityPolicy(blockedClasses: self::defaultSandboxSecurityPolicyConfig()['blocked_classes']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($this->createStub(PDO::class), 'query');
    }

    public function testDenylistModeAllowsArbitraryObjectsNotOnTheList(): void
    {
        $policy = new SecurityPolicy(blockedClasses: self::defaultSandboxSecurityPolicyConfig()['blocked_classes']);

        // no exception expected
        $policy->checkMethodAllowed(new stdClass(), 'anything');
        $policy->checkPropertyAllowed(new stdClass(), 'anything');
        $this->addToAssertionCount(2);
    }

    public function testBlockedClassesExtendsTheBuiltInDenylist(): void
    {
        $policy = new SecurityPolicy(blockedClasses: [
            ...self::defaultSandboxSecurityPolicyConfig()['blocked_classes'],
            stdClass::class,
        ]);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new stdClass(), 'anything');
    }

    public function testAllowlistModeDeniesEverythingNotOnTheAllowlist(): void
    {
        $policy = new SecurityPolicy(allowedClasses: [PDO::class]);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new stdClass(), 'anything');
    }

    public function testAllowlistModeAllowsListedClasses(): void
    {
        $policy = new SecurityPolicy(allowedClasses: [stdClass::class]);

        $policy->checkMethodAllowed(new stdClass(), 'anything');
        $policy->checkPropertyAllowed(new stdClass(), 'anything');
        $this->addToAssertionCount(2);
    }

    public function testAllowlistModeDeactivatesTheDenylistEvenForBuiltInBlockedClasses(): void
    {
        // A non-empty allow list must take over completely: an infra class normally
        // blocked by the built-in denylist is allowed once it is itself allowlisted.
        $policy = new SecurityPolicy(allowedClasses: [PDO::class]);

        $policy->checkMethodAllowed($this->createStub(PDO::class), 'query');
        $this->addToAssertionCount(1);
    }

    public function testAllowlistModeIsPropertyAware(): void
    {
        $policy = new SecurityPolicy(allowedClasses: [stdClass::class]);

        $this->expectException(SecurityNotAllowedPropertyError::class);
        $policy->checkPropertyAllowed($this->createStub(PDO::class), 'secret');
    }

    public function testSetAllowedClassesSwitchesModeAtRuntime(): void
    {
        $policy = new SecurityPolicy();

        // starts in denylist mode: unrelated object is reachable
        $policy->checkMethodAllowed(new stdClass(), 'anything');

        $policy->setAllowedClasses([PDO::class]);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new stdClass(), 'anything');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function userSecretMethodsProvider(): iterable
    {
        yield 'getPassword' => ['getPassword'];
        yield 'getPasswordRecoveryToken' => ['getPasswordRecoveryToken'];
        yield 'getTwoFactorAuthentication' => ['getTwoFactorAuthentication'];
    }

    /**
     * @dataProvider userSecretMethodsProvider
     */
    public function testUserIsBlockedByDefault(string $method): void
    {
        // GHSA-7gfm-v2fx-xrxm: User::getPassword()/getPasswordRecoveryToken() and
        // getTwoFactorAuthentication() (returns the MFA secret, models/User.php:679) must
        // not be template-reachable. The whole class is blocked by default (defense in depth).
        $policy = new SecurityPolicy(blockedClasses: self::defaultSandboxSecurityPolicyConfig()['blocked_classes']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new User(), $method);
    }

    public function testUserPropertyAccessIsBlockedByDefault(): void
    {
        $policy = new SecurityPolicy(blockedClasses: self::defaultSandboxSecurityPolicyConfig()['blocked_classes']);

        $this->expectException(SecurityNotAllowedPropertyError::class);
        $policy->checkPropertyAllowed(new User(), 'password');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function assetContentMethodsProvider(): iterable
    {
        yield 'getData' => ['getData'];
        yield 'getStream' => ['getStream'];
        yield 'getLocalFile' => ['getLocalFile'];
        yield 'getTemporaryFile' => ['getTemporaryFile'];
        yield 'getText' => ['getText'];
    }

    /**
     * @dataProvider assetContentMethodsProvider
     */
    public function testAssetContentMethodsAreHardBlockedByDefault(string $method): void
    {
        // GHSA-7gfm-v2fx-xrxm: Asset stays reachable (needed for filename/thumbnail access
        // in templates), but its content-returning methods must never be callable.
        // GHSA-mq5g-844p-6p8j: Asset\Document::getText() returns extracted document text
        // and must be blocked the same way as the other content-returning getters.
        $policy = new SecurityPolicy(hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Asset(), $method);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function emailHeaderMethodsProvider(): iterable
    {
        yield 'getSubject' => ['getSubject'];
        yield 'getTo' => ['getTo'];
        yield 'getFrom' => ['getFrom'];
        yield 'getReplyTo' => ['getReplyTo'];
        yield 'getCc' => ['getCc'];
        yield 'getBcc' => ['getBcc'];
    }

    /**
     * @dataProvider emailHeaderMethodsProvider
     */
    public function testEmailHeaderMethodsAreHardBlockedByDefault(string $method): void
    {
        // GHSA-mq5g-844p-6p8j: a Document\Email's headers can carry data from outside
        // the viewer's document workspace and must never be sandbox-reachable.
        $policy = new SecurityPolicy(hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Email(), $method);
    }

    public function testDocumentAssetTextIsHardBlockedByDefault(): void
    {
        // GHSA-mq5g-844p-6p8j: getText() only exists on Asset\Document; the block is declared
        // for the Asset base class, so check that it reaches the subclass that is affected.
        $policy = new SecurityPolicy(hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Asset\Document(), 'getText');
    }

    public function testDocumentAssetIsOtherwiseReachableByDefault(): void
    {
        $policy = new SecurityPolicy(hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods']);

        // no exception expected: page count and filename of a document asset stay usable in templates
        $policy->checkMethodAllowed(new Asset\Document(), 'getPageCount');
        $policy->checkMethodAllowed(new Asset\Document(), 'getFilename');
        $this->addToAssertionCount(2);
    }

    public function testAssetIsOtherwiseReachableByDefault(): void
    {
        $policy = new SecurityPolicy(hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods']);

        // no exception expected: only the content-returning methods are blocked
        $policy->checkMethodAllowed(new Asset(), 'getId');
        $policy->checkMethodAllowed(new Asset(), 'getFilename');
        $this->addToAssertionCount(2);
    }

    /**
     * GHSA-w9v9-v3mj-g4cp: none of the content-model classes stayed reachable-but-
     * mutable - `delete`/`save`/`saveVersion` must be unreachable regardless of which
     * of the three classes the instance belongs to.
     *
     * @return iterable<string, array{object, string}>
     */
    public static function contentModelMutationMethodsProvider(): iterable
    {
        foreach (['delete', 'save', 'saveVersion'] as $method) {
            yield "Asset::{$method}" => [new Asset(), $method];
            yield "DataObject\\Concrete::{$method}" => [new Concrete(), $method];
            yield "DataObject\\Folder::{$method}" => [new Folder(), $method];
            yield "Document::{$method}" => [new Document(), $method];
        }
    }

    /**
     * @dataProvider contentModelMutationMethodsProvider
     */
    public function testContentModelMutationMethodsAreHardBlockedByDefault(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function contentModelSetterMethodsProvider(): iterable
    {
        yield 'Asset::setFilename' => [new Asset(), 'setFilename'];
        yield 'Asset::setData' => [new Asset(), 'setData'];
        yield 'DataObject\Concrete::setKey' => [new Concrete(), 'setKey'];
        // the generic `set($fieldName, $value)` accessor also mutates and must be caught
        yield 'DataObject\Concrete::set' => [new Concrete(), 'set'];
        yield 'DataObject\Folder::setKey' => [new Folder(), 'setKey'];
        yield 'Document::setKey' => [new Document(), 'setKey'];
        // PHP method names are case-insensitive and `__call`-dispatched setters reach the
        // policy with the casing used in the template
        yield 'DataObject\Concrete::SETKEY' => [new Concrete(), 'SETKEY'];
        // direct-write methods outside the exact save/delete/saveVersion names: they write
        // through the DAO without a later `save()` call
        yield 'DataObject\Concrete::saveIndex' => [new Concrete(), 'saveIndex'];
        yield 'DataObject\Folder::saveIndex' => [new Folder(), 'saveIndex'];
        yield 'Document::saveIndex' => [new Document(), 'saveIndex'];
        yield 'Asset::deleteAutoSaveVersions' => [new Asset(), 'deleteAutoSaveVersions'];
        yield 'DataObject\Concrete::deleteAutoSaveVersions' => [new Concrete(), 'deleteAutoSaveVersions'];
        yield 'Document::deleteAutoSaveVersions' => [new Document(), 'deleteAutoSaveVersions'];
        yield 'DataObject\Folder::SAVEINDEX' => [new Folder(), 'SAVEINDEX'];
        // static factories that persist immediately can be invoked through an instance
        yield 'Asset::create' => [new Asset(), 'create'];
        yield 'Document::create' => [new Document(), 'create'];
        yield 'DataObject\Folder::create' => [new Folder(), 'create'];
        // direct tree-lock / property / metadata / thumbnail mutations
        yield 'Asset::unlockPropagate' => [new Asset(), 'unlockPropagate'];
        yield 'DataObject\Concrete::unlockPropagate' => [new Concrete(), 'unlockPropagate'];
        yield 'Document::unlockPropagate' => [new Document(), 'unlockPropagate'];
        yield 'Asset::removeProperty' => [new Asset(), 'removeProperty'];
        yield 'Asset::addMetadata' => [new Asset(), 'addMetadata'];
        yield 'Asset::removeMetadata' => [new Asset(), 'removeMetadata'];
        yield 'Asset::removeCustomSetting' => [new Asset(), 'removeCustomSetting'];
        yield 'Asset::clearThumbnails' => [new Asset(), 'clearThumbnails'];
        // chained calls: mutable models that are reachable through allowed getters
        // (`Concrete::getClass()`, `getDependencies()`, `getProperties()`)
        yield 'ClassDefinition::delete' => [new ClassDefinition(), 'delete'];
        yield 'ClassDefinition::save' => [new ClassDefinition(), 'save'];
        yield 'ClassDefinition::rename' => [new ClassDefinition(), 'rename'];
        yield 'ClassDefinition::generateClassFiles' => [new ClassDefinition(), 'generateClassFiles'];
        yield 'Dependency::cleanAllForElement' => [new Dependency(), 'cleanAllForElement'];
        yield 'Dependency::clean' => [new Dependency(), 'clean'];
        // models reachable through functions/getters whose persisting methods are not named like a setter
        // (static methods can also be invoked through an instance)
        yield 'Element\\Tag::batchAssignTagsToElement' => [new Tag(), 'batchAssignTagsToElement'];
        yield 'Element\\Tag::BATCHASSIGNTAGSTOELEMENT' => [new Tag(), 'BATCHASSIGNTAGSTOELEMENT'];
        yield 'Element\\Editlock::lock' => [new Editlock(), 'lock'];
        yield 'Element\\Recyclebin::flush' => [new Recyclebin(), 'flush'];
        yield 'Translation::importTranslationsFromFile' => [new Translation(), 'importTranslationsFromFile'];
        yield 'Element\\Recyclebin\\Item::restore' => [new Recyclebin\Item(), 'restore'];
        yield 'Property::setData' => [new Property(), 'setData'];
        // persistence gateways reached through allowed getters: dump*/update* write through the
        // DAO or the definition files without a later `save()` call
        yield 'ClassDefinition::dumpClass' => [new ClassDefinition(), 'dumpClass'];
        yield 'ClassDefinition::DUMPCLASS' => [new ClassDefinition(), 'DUMPCLASS'];
        yield 'Asset::updateCustomSettings' => [new Asset(), 'updateCustomSettings'];
        // URL slug values (generated getters return them) are persisted but not AbstractModel
        yield 'Data\\UrlSlug::delete' => [new UrlSlug('x'), 'delete'];
        yield 'Data\\UrlSlug::DELETE' => [new UrlSlug('x'), 'DELETE'];
        yield 'Data\\UrlSlug::setSlug' => [new UrlSlug('x'), 'setSlug'];
        yield 'Data\\UrlSlug::createFromDataRow' => [new UrlSlug('x'), 'createFromDataRow'];
        yield 'Data\\UrlSlug::handleClassDeleted' => [new UrlSlug('x'), 'handleClassDeleted'];
        // read-looking admin-UI deserialisers that persist (Consent field definition writes Notes)
        yield 'ClassDefinition\\Data\\Consent::getDataFromEditmode' => [new Consent(), 'getDataFromEditmode'];
        yield 'ClassDefinition\\Data\\Consent::getDiffDataFromEditmode' => [new Consent(), 'getDiffDataFromEditmode'];
        yield 'ClassDefinition\\Data\\Consent::GETDATAFROMEDITMODE' => [new Consent(), 'GETDATAFROMEDITMODE'];
        yield 'ClassDefinition\\Data\\Input::getDataForEditmode' => [new Input(), 'getDataForEditmode'];
        // field definitions persist immediately through save($object)/delete($object)/classSaved($class)
        yield 'ClassDefinition\\Data\\Fieldcollections::save' => [new Fieldcollections(), 'save'];
        yield 'ClassDefinition\\Data\\Fieldcollections::delete' => [new Fieldcollections(), 'delete'];
        yield 'ClassDefinition\\Data\\Localizedfields::save' => [new Localizedfields(), 'save'];
        yield 'ClassDefinition\\Data\\Localizedfields::DELETE' => [new Localizedfields(), 'DELETE'];
        yield 'ClassDefinition\\Data\\Classificationstore::classSaved' => [new Classificationstore(), 'classSaved'];
        yield 'ClassDefinition\\Data\\Classificationstore::CLASSDELETED' => [new Classificationstore(), 'CLASSDELETED'];
        // verifyPassword() rehashes and saves the object (and is a password oracle); calculateDelta() inserts rows
        yield 'ClassDefinition\\Data\\Password::verifyPassword' => [new Password(), 'verifyPassword'];
        yield 'ClassDefinition\\Data\\Password::VERIFYPASSWORD' => [new Password(), 'VERIFYPASSWORD'];
        yield 'ClassDefinition\\Data\\ManyToManyRelation::calculateDelta' => [new ManyToManyRelation(), 'calculateDelta'];
        yield 'ClassDefinition\\Data\\ManyToManyRelation::CalculateDelta' => [new ManyToManyRelation(), 'CalculateDelta'];
        yield 'ClassDefinition\\Data::setName' => [new Input(), 'setName'];
        yield 'ClassDefinition\\Data::setMandatory' => [new Input(), 'setMandatory'];
    }

    /**
     * `get*` methods that persist as a side effect cannot be told apart by name, so they are
     * hard-blocked by exact name.
     */
    public function testImageGetDimensionsIsHardBlockedByDefault(): void
    {
        // getDimensions($path, true) stores dimensions read from a caller-chosen path
        $policy = new SecurityPolicy(
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Image(), 'getDimensions');
    }

    /**
     * getImageTransformInstance() returns an object that is not a Pimcore model, so the other
     * denylists do not apply to it once returned; the method itself has to be blocked.
     */
    public function testImageGetImageTransformInstanceIsHardBlockedByDefault(): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Image(), 'getImageTransformInstance');
    }

    public function testImageGetImageTransformInstanceSurvivesAllowlistMode(): void
    {
        $policy = new SecurityPolicy(
            allowedClasses: [Image::class],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Image(), 'getImageTransformInstance');
    }

    /**
     * PHP method names are case-insensitive, so the exact-name hard blocks must be too.
     *
     * @return iterable<string, array{object, string}>
     */
    public static function differentlyCasedHardBlockedMethodsProvider(): iterable
    {
        yield 'Image::GETDIMENSIONS' => [new Image(), 'GETDIMENSIONS'];
        yield 'Image::getdimensions' => [new Image(), 'getdimensions'];
        yield 'Image::GETIMAGETRANSFORMINSTANCE' => [new Image(), 'GETIMAGETRANSFORMINSTANCE'];
        yield 'Image::getimagetransforminstance' => [new Image(), 'getimagetransforminstance'];
        yield 'Asset::GetData' => [new Asset(), 'GetData'];
        yield 'Asset::GETLOCALFILE' => [new Asset(), 'GETLOCALFILE'];
        yield 'User::GETPASSWORD' => [new User(), 'GETPASSWORD'];
        yield 'User::getpasswordrecoverytoken' => [new User(), 'getpasswordrecoverytoken'];
        yield 'Asset::SAVE' => [new Asset(), 'SAVE'];
        yield 'Document::Delete' => [new Document(), 'Delete'];
    }

    /**
     * @dataProvider differentlyCasedHardBlockedMethodsProvider
     */
    public function testHardBlockedMethodsAreMatchedCaseInsensitively(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * @dataProvider differentlyCasedHardBlockedMethodsProvider
     */
    public function testCaseInsensitiveHardBlocksSurviveAllowlistMode(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(
            allowedClasses: [$instance::class],
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * `UrlSlug::getAction()` deletes the slug row when its field definition is gone, so a
     * read-looking getter can still destroy data.
     */
    public function testUrlSlugGetActionIsHardBlockedWhileOtherReadsStayReachable(): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $policy->checkMethodAllowed(new UrlSlug('x'), 'getSlug');
        $policy->checkMethodAllowed(new UrlSlug('x'), 'getSiteId');
        $this->addToAssertionCount(2);

        foreach (['getAction', 'GETACTION'] as $method) {
            try {
                $policy->checkMethodAllowed(new UrlSlug('x'), $method);
                $this->fail($method . ' must be blocked');
            } catch (SecurityNotAllowedMethodError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testImageGetDimensionsSurvivesAllowlistMode(): void
    {
        $policy = new SecurityPolicy(
            allowedClasses: [Image::class],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Image(), 'getDimensions');
    }

    /**
     * End-to-end chain: every hop of a template such as
     * `object.getClass().getFieldDefinition('x').setName('y')` or
     * `object.getClass().dumpClass()` is checked individually by Twig, so the getters
     * must stay reachable while the final mutating call must not.
     */
    public function testChainedClassDefinitionPersistenceIsBlockedWhileReadsStayReachable(): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        // hops that must keep working
        $policy->checkMethodAllowed(new Concrete(), 'getClass');
        $policy->checkMethodAllowed(new ClassDefinition(), 'getFieldDefinition');
        $policy->checkMethodAllowed(new Input(), 'getName');
        $policy->checkMethodAllowed(new Input(), 'isMandatory');
        $policy->checkMethodAllowed(new Consent(), 'getName');
        $this->addToAssertionCount(5);

        // hops that persist or mutate
        foreach ([[new ClassDefinition(), 'dumpClass'], [new Input(), 'setName']] as [$instance, $method]) {
            try {
                $policy->checkMethodAllowed($instance, $method);
                $this->fail(sprintf('%s::%s must be blocked', $instance::class, $method));
            } catch (SecurityNotAllowedMethodError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @dataProvider contentModelSetterMethodsProvider
     */
    public function testContentModelSettersAreHardBlockedByDefault(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    public function testContentModelReadMethodsRemainReachableByDefault(): void
    {
        // the fix must not turn the content-model classes into infrastructure-style
        // blocked classes - safe read access (needed by Email/Dynamic Text rendering)
        // must keep working.
        $policy = new SecurityPolicy(
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $policy->checkMethodAllowed(new Asset(), 'getId');
        $policy->checkMethodAllowed(new Asset(), 'getFilename');
        $policy->checkMethodAllowed(new Concrete(), 'getId');
        $policy->checkMethodAllowed(new Concrete(), 'getKey');
        $policy->checkMethodAllowed(new Folder(), 'getKey');
        $policy->checkMethodAllowed(new Document(), 'getId');
        $policy->checkMethodAllowed(new Document(), 'getKey');
        $policy->checkMethodAllowed(new ClassDefinition(), 'getId');
        $policy->checkMethodAllowed(new Dependency(), 'getRequires');
        // is*/has* and the generic `get($fieldName)` accessor stay reachable
        $policy->checkMethodAllowed(new Document(), 'isPublished');
        $policy->checkMethodAllowed(new Document(), 'hasChildren');
        $policy->checkMethodAllowed(new Concrete(), 'get');
        $policy->checkMethodAllowed(new Image(), 'getWidth');
        // established read operations of listings and editables on models
        $policy->checkMethodAllowed(new DataObjectListing(), 'count');
        $policy->checkMethodAllowed(new DataObjectListing(), 'load');
        $policy->checkMethodAllowed($this->createStub(Editable\Input::class), 'render');
        $policy->checkMethodAllowed($this->createStub(Editable\Areablock::class), 'renderIndex');
        $this->addToAssertionCount(17);
    }

    /**
     * @dataProvider contentModelMutationMethodsProvider
     */
    public function testHardBlockedMethodsSurviveAllowlistModeForContentModelClasses(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(
            allowedClasses: [Asset::class, Concrete::class, Folder::class, Document::class],
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * @dataProvider contentModelSetterMethodsProvider
     */
    public function testHardBlockedMethodPatternsSurviveAllowlistMode(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(
            allowedClasses: [Asset::class, Concrete::class, Folder::class, Document::class],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * `AbstractModel::__call()` forwards undeclared methods to the DAO, which would otherwise
     * reach the database layer under the model's class name.
     *
     * @return iterable<string, array{object, string}>
     */
    public static function daoDelegatedMethodsProvider(): iterable
    {
        yield 'Asset::beginTransaction' => [new Asset(), 'beginTransaction'];
        yield 'Asset::commit' => [new Asset(), 'commit'];
        yield 'Asset::rollBack' => [new Asset(), 'rollBack'];
        yield 'Asset::moveThumbnailCache' => [new Asset(), 'moveThumbnailCache'];
        yield 'Asset::BEGINTRANSACTION' => [new Asset(), 'BEGINTRANSACTION'];
        // the magic methods are public: calling __call directly would forward any name to the DAO
        yield 'Asset::__call' => [new Asset(), '__call'];
        yield 'Asset::__CALL' => [new Asset(), '__CALL'];
        yield 'DataObject\\Concrete::__call' => [new Concrete(), '__call'];
        yield 'DataObject\\Folder::__Call' => [new Folder(), '__Call'];
        yield 'Document::__call' => [new Document(), '__call'];
        yield 'Asset::__get' => [new Asset(), '__get'];
        yield 'Asset::__set' => [new Asset(), '__set'];
        yield 'Asset::__clone' => [new Asset(), '__clone'];
        // DAO getters that take row locks or load and mutate the object: not the audited listing reads
        yield 'Asset::getVersionCountForUpdate' => [new Asset(), 'getVersionCountForUpdate'];
        yield 'Document::getVersionCountForUpdate' => [new Document(), 'getVersionCountForUpdate'];
        yield 'DataObject\\Concrete::getVersionCountForUpdate' => [new Concrete(), 'getVersionCountForUpdate'];
        yield 'DataObject\\Concrete::getCurrentFullPathForUpdate' => [new Concrete(), 'getCurrentFullPathForUpdate'];
        yield 'DataObject\\Folder::GETCURRENTFULLPATHFORUPDATE' => [new Folder(), 'GETCURRENTFULLPATHFORUPDATE'];
        yield 'Asset::getSomethingDelegatedToTheDao' => [new Asset(), 'getSomethingDelegatedToTheDao'];
        yield 'DataObject\\Listing::getQueryBuilder' => [new DataObjectListing(), 'getQueryBuilder'];
        yield 'DataObject\\Listing::getDataArray' => [new DataObjectListing(), 'getDataArray'];
        yield 'Document::updateChildPaths' => [new Document(), 'updateChildPaths'];
        yield 'DataObject\\Concrete::beginTransaction' => [new Concrete(), 'beginTransaction'];
        yield 'DataObject\\Folder::moveSomethingInTheDao' => [new Folder(), 'moveSomethingInTheDao'];
    }

    /**
     * @dataProvider daoDelegatedMethodsProvider
     */
    public function testDaoDelegatedMethodsAreDeniedOnModels(object $instance, string $method): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * @dataProvider daoDelegatedMethodsProvider
     */
    public function testDaoDelegatedMethodsAreDeniedInAllowlistMode(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(allowedClasses: [$instance::class]);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    public function testAuditedDelegatedListingReadsAndOwnMagicAccessorsStayReachable(): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        // Listing::load() & co. are not declared on the class: they are delegated to the DAO
        foreach (['count', 'load', 'loadIdList', 'loadIdPathList', 'getTotalCount', 'getCount', 'GETTOTALCOUNT'] as $method) {
            $policy->checkMethodAllowed(new DataObjectListing(), $method);
        }

        // a model with its own __call() serves its own accessors (not delegated to the DAO)
        $policy->checkMethodAllowed(new ObjectMetadata('field', ['col']), 'getCol');
        $this->addToAssertionCount(8);
    }

    /**
     * Consumers that build their own policy (e.g. a bundle with its own sandbox) never pass the
     * patterns; they must still get the mutation blocks.
     *
     * @dataProvider contentModelSetterMethodsProvider
     */
    public function testBuiltInPatternsApplyWhenNoPatternsArePassed(object $instance, string $method): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * A site that allowlists a field-definition class must not get its persistence entry points back.
     *
     * @dataProvider contentModelSetterMethodsProvider
     */
    public function testBuiltInPatternsSurviveAllowlistModeForTheInstanceClass(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(allowedClasses: [$instance::class]);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * The `get*` methods that persist as a side effect, or hand back a non-model object whose own
     * methods are otherwise unrestricted, must be blocked for consumers that build their own
     * policy and pass nothing, in default and allowlist mode.
     *
     * @return iterable<string, array{object, string}>
     */
    public static function persistingGettersProvider(): iterable
    {
        yield 'Image::getDimensions' => [new Image(), 'getDimensions'];
        yield 'Image::GETDIMENSIONS' => [new Image(), 'GETDIMENSIONS'];
        yield 'Image::getImageTransformInstance' => [new Image(), 'getImageTransformInstance'];
        yield 'Image::GETIMAGETRANSFORMINSTANCE' => [new Image(), 'GETIMAGETRANSFORMINSTANCE'];
        yield 'UrlSlug::getAction' => [new UrlSlug('x'), 'getAction'];
        yield 'UrlSlug::GETACTION' => [new UrlSlug('x'), 'GETACTION'];
    }

    /**
     * @dataProvider persistingGettersProvider
     */
    public function testPersistingGettersAreBlockedWhenNothingIsPassed(object $instance, string $method): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    /**
     * @dataProvider persistingGettersProvider
     */
    public function testPersistingGettersAreBlockedInAllowlistModeWhenNothingElseIsPassed(object $instance, string $method): void
    {
        $policy = new SecurityPolicy(allowedClasses: [$instance::class]);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($instance, $method);
    }

    public function testExplicitEmptyPatternListDisablesTheBuiltInPatterns(): void
    {
        $policy = new SecurityPolicy(hardBlockedMethodPatterns: []);

        $policy->checkMethodAllowed(new Asset(), 'setKey');
        $this->addToAssertionCount(1);
    }

    /**
     * The built-in defaults and the shipped configuration defaults are two copies of the same
     * list: keep them from drifting apart.
     */
    public function testBuiltInPatternsMirrorTheConfigurationDefaults(): void
    {
        $builtIn = (new ReflectionClassConstant(SecurityPolicy::class, 'DEFAULT_HARD_BLOCKED_METHOD_PATTERNS'))->getValue();

        $this->assertSame(
            self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
            $builtIn,
        );
    }

    public function testMalformedHardBlockedMethodPatternIsRejectedByConstructor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SecurityPolicy(hardBlockedMethodPatterns: [stdClass::class => ['/^set(/']]);
    }

    public function testMalformedHardBlockedMethodPatternIsRejectedBySetter(): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(InvalidArgumentException::class);
        $policy->setHardBlockedMethodPatterns([stdClass::class => ['not-a-pattern']]);
    }

    public function testScalarPatternListIsRejectedByConstructor(): void
    {
        // easy-to-make mistake: a bare pattern instead of a list of patterns must not fail open
        $this->expectException(InvalidArgumentException::class);
        new SecurityPolicy(hardBlockedMethodPatterns: [stdClass::class => '/^set/']);
    }

    public function testScalarPatternListIsRejectedBySetter(): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(InvalidArgumentException::class);
        $policy->setHardBlockedMethodPatterns([stdClass::class => '/^set/']);
    }

    public function testRejectedPatternsLeaveThePreviousPatternsInEffect(): void
    {
        $policy = new SecurityPolicy(hardBlockedMethodPatterns: [stdClass::class => ['/^set/']]);

        try {
            $policy->setHardBlockedMethodPatterns([stdClass::class => '/^get/']);
            $this->fail('a scalar pattern list must be rejected');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new stdClass(), 'setAnything');
    }

    public function testHardBlockedMethodPatternsCanBeSetAtRuntime(): void
    {
        $policy = new SecurityPolicy();

        // starts with no patterns configured: reachable
        $policy->checkMethodAllowed(new stdClass(), 'setAnything');

        $policy->setHardBlockedMethodPatterns([stdClass::class => ['/^set/']]);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new stdClass(), 'setAnything');
    }

    /**
     * @dataProvider userSecretMethodsProvider
     */
    public function testHardBlockedMethodsSurviveAllowlistModeForUser(string $method): void
    {
        // Even if a site explicitly allowlists User (e.g. to expose getFirstname()), the
        // secret-returning methods - including getTwoFactorAuthentication(), which returns
        // the MFA secret - must remain unreachable.
        $policy = new SecurityPolicy(
            allowedClasses: [User::class],
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new User(), $method);
    }

    public function testHardBlockedMethodsSurviveAllowlistModeForAsset(): void
    {
        $policy = new SecurityPolicy(
            allowedClasses: [Asset::class],
            hardBlockedMethods: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_methods'],
        );

        // getId remains reachable via the allowlist ...
        $policy->checkMethodAllowed(new Asset(), 'getId');
        $this->addToAssertionCount(1);

        // ... but getData is hard-blocked regardless.
        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Asset(), 'getData');
    }

    /**
     * All `pimcore_*` id/path lookup functions - each hands back a live model instance
     * looked up by an arbitrary id/path. All of them ship in `blocked_functions`.
     *
     * @return iterable<string, array{string}>
     */
    public static function allIdLookupPimcoreFunctionsProvider(): iterable
    {
        yield 'pimcore_asset' => ['pimcore_asset'];
        yield 'pimcore_asset_by_path' => ['pimcore_asset_by_path'];
        yield 'pimcore_document' => ['pimcore_document'];
        yield 'pimcore_document_by_path' => ['pimcore_document_by_path'];
        yield 'pimcore_document_wrap_hardlink' => ['pimcore_document_wrap_hardlink'];
        yield 'pimcore_object' => ['pimcore_object'];
        yield 'pimcore_object_by_path' => ['pimcore_object_by_path'];
        yield 'pimcore_object_classificationstore_group' => ['pimcore_object_classificationstore_group'];
        yield 'pimcore_object_brick_definition_key' => ['pimcore_object_brick_definition_key'];
        yield 'pimcore_site' => ['pimcore_site'];
        yield 'pimcore_site_by_root_id' => ['pimcore_site_by_root_id'];
        yield 'pimcore_site_by_domain' => ['pimcore_site_by_domain'];
        yield 'pimcore_site_current' => ['pimcore_site_current'];
        yield 'pimcore_user' => ['pimcore_user'];
    }

    /**
     * Every function that ships in `blocked_functions`: the id/path lookups above plus the functions with
     * a filesystem, state or secret oracle.
     *
     * @return iterable<string, array{string}>
     */
    public static function blockedByDefaultFunctionsProvider(): iterable
    {
        yield from self::allIdLookupPimcoreFunctionsProvider();
        yield 'pimcore_file_exists' => ['pimcore_file_exists'];
        yield 'pimcore_asset_version_preview' => ['pimcore_asset_version_preview'];
        yield 'pimcore_image_version_preview' => ['pimcore_image_version_preview'];
        yield 'pimcore_dump' => ['pimcore_dump'];
        yield 'pimcore_website_config' => ['pimcore_website_config'];
    }

    public function testPimcoreUserIsNotAutoAllowedByDefault(): void
    {
        // pimcore_user(1) hands back a live User instance looked up by id: blocked out of the box,
        // even when a site lists it in the `functions` allowlist.
        $policy = self::defaultPolicyAllowing('pimcore_user');

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['pimcore_user']);
    }

    public function testPimcoreFileExistsIsNotAutoAllowedByDefault(): void
    {
        // GHSA-7m33-xgw9-j3g7: pimcore_file_exists() calls PHP's is_file() directly on
        // its argument, letting a sandboxed template use the boolean result as a
        // filesystem-existence oracle for any path reachable by the PHP process.
        $policy = self::defaultPolicyAllowing('pimcore_file_exists');

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['pimcore_file_exists']);
    }

    public function testPimcoreDumpIsNotAutoAllowedByDefault(): void
    {
        // pimcore_dump() clones whatever it is given without going through the policy, so a
        // sandboxed template could dump objects whose methods and properties it may not access.
        $policy = self::defaultPolicyAllowing('pimcore_dump');

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['pimcore_dump']);
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function requestStateClassesProvider(): iterable
    {
        yield 'app variable' => [new AppVariable()];
        yield 'request' => [new Request()];
        yield 'request stack' => [new RequestStack()];
        yield 'server bag' => [new ServerBag()];
        yield 'input bag' => [new InputBag()];
        yield 'header bag' => [new HeaderBag()];
    }

    /**
     * @dataProvider requestStateClassesProvider
     */
    public function testRequestStateIsBlockedByDefault(object $instance): void
    {
        // the request (server variables incl. the environment, headers, cookies, session) must not be
        // template-reachable, neither through the global `app` variable nor through any other object
        $policy = new SecurityPolicy(blockedClasses: self::defaultSandboxSecurityPolicyConfig()['blocked_classes']);

        try {
            $policy->checkMethodAllowed($instance, 'get');
            $this->fail($instance::class . ' must be blocked');
        } catch (SecurityNotAllowedMethodError) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(SecurityNotAllowedPropertyError::class);
        $policy->checkPropertyAllowed($instance, 'server');
    }

    public function testSessionIsBlockedByDefault(): void
    {
        $policy = new SecurityPolicy(blockedClasses: self::defaultSandboxSecurityPolicyConfig()['blocked_classes']);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed($this->createStub(SessionInterface::class), 'get');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fileReadDeleteFunctionsProvider(): iterable
    {
        yield 'pimcore_asset_version_preview' => ['pimcore_asset_version_preview'];
        yield 'pimcore_image_version_preview' => ['pimcore_image_version_preview'];
    }

    /**
     * @dataProvider fileReadDeleteFunctionsProvider
     */
    public function testFileReadDeleteFunctionsAreNotAutoAllowedByDefault(string $function): void
    {
        // GHSA-f5q9-27jc-vxm9: HelpersExtension::getAssetVersionPreview()/
        // getImageVersionPreview() take an arbitrary filesystem path, read its contents
        // (returned base64-encoded) and then delete it - letting a sandboxed template
        // read and destroy any file reachable by the PHP process (e.g. `.env`).
        $policy = self::defaultPolicyAllowing($function);

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], [$function]);
    }

    /**
     * @dataProvider blockedByDefaultFunctionsProvider
     */
    public function testFunctionsAreBlockedByDefaultEvenWhenListedInTheFunctionAllowlist(string $function): void
    {
        // the denylist wins over the `functions` allowlist: a site cannot switch these back on
        $this->expectException(SecurityNotAllowedFunctionError::class);
        self::defaultPolicyAllowing($function)->checkSecurity([], [], [$function]);
    }

    /**
     * @dataProvider blockedByDefaultFunctionsProvider
     */
    public function testFunctionsBlockedByDefaultAreDeniedWithoutAllowlistEntryToo(string $function): void
    {
        $policy = new SecurityPolicy(
            allowedFunctions: self::defaultSandboxSecurityPolicyConfig()['functions'],
            blockedFunctions: self::defaultSandboxSecurityPolicyConfig()['blocked_functions'],
        );

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], [$function]);
    }

    public function testShippedBlockedFunctionsAreExactlyTheExpectedSet(): void
    {
        // adding to or removing from the shipped denylist has to be a conscious change of this list
        $this->assertEqualsCanonicalizing(
            array_column(iterator_to_array(self::blockedByDefaultFunctionsProvider()), 0),
            self::defaultSandboxSecurityPolicyConfig()['blocked_functions'],
        );
    }

    public function testShippedFunctionAllowlistContainsNoPimcoreFunction(): void
    {
        $functions = self::defaultSandboxSecurityPolicyConfig()['functions'];

        $this->assertNotEmpty($functions);
        foreach ($functions as $function) {
            $this->assertStringStartsNotWith('pimcore_', $function);
        }
    }

    public function testShippedFunctionAllowlistStillAllowsPathAndAsset(): void
    {
        $policy = new SecurityPolicy(
            allowedFunctions: self::defaultSandboxSecurityPolicyConfig()['functions'],
            blockedFunctions: self::defaultSandboxSecurityPolicyConfig()['blocked_functions'],
        );

        $policy->checkSecurity([], [], ['path', 'asset']);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notBlockedPimcoreFunctionsProvider(): iterable
    {
        yield 'helper function' => ['pimcore_head_title'];
        yield 'url helper' => ['pimcore_url'];
        yield 'cache helper' => ['pimcore_cache'];
        yield 'unknown function' => ['pimcore_does_not_exist'];
    }

    /**
     * @dataProvider notBlockedPimcoreFunctionsProvider
     */
    public function testPimcoreFunctionsAreNotAllowedJustByTheirPrefix(string $function): void
    {
        $policy = new SecurityPolicy(
            allowedFunctions: self::defaultSandboxSecurityPolicyConfig()['functions'],
            blockedFunctions: self::defaultSandboxSecurityPolicyConfig()['blocked_functions'],
        );

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], [$function]);
    }

    public function testPimcoreFunctionsAreNotAllowedByAnEmptyPolicy(): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['pimcore_head_title']);
    }

    /**
     * @dataProvider notBlockedPimcoreFunctionsProvider
     */
    public function testPimcoreFunctionCanBeAllowedExplicitly(string $function): void
    {
        $policy = self::defaultPolicyAllowing($function);

        // no exception expected: listed in `functions` and not on the denylist
        $policy->checkSecurity([], [], [$function]);
        $this->addToAssertionCount(1);
    }

    public function testOnlyTheListedPimcoreFunctionIsAllowed(): void
    {
        $policy = self::defaultPolicyAllowing('pimcore_head_title');

        $policy->checkSecurity([], [], ['pimcore_head_title']);

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['pimcore_head_title', 'pimcore_url']);
    }

    public function testIdLookupPimcoreFunctionCanBeAllowedWhenItIsNotBlocked(): void
    {
        $policy = new SecurityPolicy(allowedFunctions: ['pimcore_user']);

        // no exception expected: nothing blocks it in a policy built without the shipped denylist
        $policy->checkSecurity([], [], ['pimcore_user']);
        $this->addToAssertionCount(1);
    }

    public function testNonPimcoreFunctionsStillRequireExplicitAllow(): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['file_get_contents']);
    }

    public function testBlockedFunctionsExtendsTheBuiltInDenylist(): void
    {
        $defaultBlockedFunctions = self::defaultSandboxSecurityPolicyConfig()['blocked_functions'];
        // a function the built-in denylist does not contain, so only the appended entry can block it
        $this->assertNotContains('pimcore_url', $defaultBlockedFunctions);

        // allowed by the site, and not on the shipped denylist
        $allowed = new SecurityPolicy(allowedFunctions: ['pimcore_url'], blockedFunctions: $defaultBlockedFunctions);
        $allowed->checkSecurity([], [], ['pimcore_url']);
        $this->addToAssertionCount(1);

        // allowed by the site, but appended to the denylist
        $policy = new SecurityPolicy(allowedFunctions: ['pimcore_url'], blockedFunctions: [...$defaultBlockedFunctions, 'pimcore_url']);

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['pimcore_url']);
    }

    public function testPimcoreWebsiteConfigIsNotAutoAllowedByDefault(): void
    {
        // GHSA-fq3q-7w2w-8q9f: WebsiteConfigExtension::getWebsiteConfig() returns the
        // complete website configuration - including secrets such as the private
        // reCAPTCHA key - for a null key, and a single secret value for an explicit key
        // such as `recaptchaPrivate`. Neither call must be reachable from a sandboxed
        // Email/Dynamic Text template.
        $policy = self::defaultPolicyAllowing('pimcore_website_config');

        $this->expectException(SecurityNotAllowedFunctionError::class);
        $policy->checkSecurity([], [], ['pimcore_website_config']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function callableTakingMethodProvider(): array
    {
        return [
            'uasort' => ['uasort'],
            'uksort' => ['uksort'],
            'setIteratorClass' => ['setIteratorClass'],
            'exchangeArray' => ['exchangeArray'],
            'upper-case' => ['UASORT'],
            'mixed-case' => ['SetIteratorClass'],
        ];
    }

    /**
     * @dataProvider callableTakingMethodProvider
     */
    public function testCallableTakingMethodsOnContainerAreDenied(string $method): void
    {
        $policy = new SecurityPolicy();

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Container(), $method);
    }

    /**
     * @dataProvider callableTakingMethodProvider
     */
    public function testCallableTakingMethodsOnArrayObjectAndIteratorAreDenied(string $method): void
    {
        $policy = new SecurityPolicy();

        foreach ([new ArrayObject(), new ArrayIterator()] as $object) {
            try {
                $policy->checkMethodAllowed($object, $method);
                $this->fail($method . ' must be denied on ' . $object::class);
            } catch (SecurityNotAllowedMethodError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @dataProvider callableTakingMethodProvider
     */
    public function testCallableTakingMethodsDeniedInAllowlistModeAndWithoutPatterns(string $method): void
    {
        $policy = new SecurityPolicy(allowedClasses: [ArrayObject::class], hardBlockedMethodPatterns: []);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Container(), $method);
    }

    public function testCallableTakingMethodsDeniedWithoutPatternsInDenylistMode(): void
    {
        $policy = new SecurityPolicy(hardBlockedMethodPatterns: []);

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new Container(), 'uasort');
    }

    public function testPlainContainerMethodsStillAllowed(): void
    {
        $policy = new SecurityPolicy();

        foreach ([new Container(), new ArrayObject(), new ArrayIterator()] as $object) {
            foreach (['append', 'count', 'offsetGet', 'getIterator'] as $method) {
                $policy->checkMethodAllowed($object, $method);
            }
        }
        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider callableTakingMethodProvider
     */
    public function testCallableTakingMethodsOnHelperAreDenied(string $method): void
    {
        $policies = [
            new SecurityPolicy(),
            new SecurityPolicy(allowedClasses: [HeadTitle::class]),
            new SecurityPolicy(hardBlockedMethodPatterns: []),
            new SecurityPolicy(allowedClasses: [HeadTitle::class], hardBlockedMethodPatterns: []),
        ];

        foreach ($policies as $policy) {
            try {
                $policy->checkMethodAllowed(new HeadTitle(new ContainerService()), $method);
                $this->fail($method . ' must be denied on a placeholder helper');
            } catch (SecurityNotAllowedMethodError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPlainHelperMethodsStillAllowed(): void
    {
        $policy = new SecurityPolicy();

        foreach (['append', 'prepend', 'set', 'toString'] as $method) {
            $policy->checkMethodAllowed(new HeadTitle(new ContainerService()), $method);
        }
        $this->addToAssertionCount(1);
    }

    public static function navigationMutatorProvider(): iterable
    {
        foreach (['addPage', 'ADDPAGE', 'addPages', 'setPages', 'removePage', 'removePages'] as $m) {
            yield $m => [$m];
        }
    }

    /**
     * @dataProvider navigationMutatorProvider
     */
    public function testNavigationContainerMutatorsAreHardBlockedByDefault(string $method): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new NavigationContainer(), $method);
    }

    /**
     * @dataProvider navigationMutatorProvider
     */
    public function testNavigationPageMutatorsAreHardBlockedInAllowlistMode(string $method): void
    {
        $policy = new SecurityPolicy(
            allowedClasses: [NavigationUrl::class],
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );

        $this->expectException(SecurityNotAllowedMethodError::class);
        $policy->checkMethodAllowed(new NavigationUrl(['uri' => '/x']), $method);
    }

    public function testNavigationReadMethodsStayAllowed(): void
    {
        $policy = new SecurityPolicy(
            hardBlockedMethodPatterns: self::defaultSandboxSecurityPolicyConfig()['hard_blocked_method_patterns'],
        );
        $container = new NavigationContainer();
        $policy->checkMethodAllowed($container, 'getPages');
        $policy->checkMethodAllowed($container, 'count');
        $this->addToAssertionCount(1);
    }
}
