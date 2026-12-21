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

namespace Pimcore\Bundle\CoreBundle\DependencyInjection;

use InvalidArgumentException;
use Monolog\Level;
use Pimcore;
use Pimcore\Bundle\CoreBundle\EventListener\TranslationDebugListener;
use Pimcore\Bundle\InstallBundle\Installer;
use Pimcore\Cdn\AssetWebPath;
use Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface;
use Pimcore\Controller\Config\Template\BundleTemplateProvider;
use Pimcore\Controller\Config\Template\ProjectTemplateProvider;
use Pimcore\Extension\Document\Areabrick\Attribute\AsAreabrick;
use Pimcore\Helper\SymfonyExpression\ReadOnlyValueAdapterInterface;
use Pimcore\Http\Context\PimcoreContextGuesser;
use Pimcore\Loader\ImplementationLoader\ClassMapLoader;
use Pimcore\Loader\ImplementationLoader\PrefixLoader;
use Pimcore\Model\DataObject\Classificationstore\ReferenceTranslatorInterface;
use Pimcore\Model\Document\Editable\Loader\EditableLoader;
use Pimcore\Model\Document\Editable\Loader\PrefixLoader as DocumentEditablePrefixLoader;
use Pimcore\Model\Factory;
use Pimcore\Telemetry\Snapshot\SnapshotCollectorInterface;
use Pimcore\Telemetry\TelemetrySettings;
use Pimcore\Telemetry\Usage\BundleUsageProviderInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\DependencyInjection\ConfigurableExtension;

/**
 * @internal
 */
final class PimcoreCoreExtension extends ConfigurableExtension implements PrependExtensionInterface
{
    public function getAlias(): string
    {
        return 'pimcore';
    }

    public function loadInternal(array $config, ContainerBuilder $container): void
    {
        // on container build the shutdown handler shouldn't be called
        // for details please see https://github.com/pimcore/pimcore/issues/4709
        Pimcore::disableShutdown();

        // performance improvement, see https://github.com/symfony/symfony/pull/26276/files
        if (!$container->hasParameter('.container.dumper.inline_class_loader')) {
            $container->setParameter('.container.dumper.inline_class_loader', true);
        }

        // bundle manager/locator config
        $container->setParameter('pimcore.extensions.bundles.search_paths', $config['bundles']['search_paths']);
        $container->setParameter('pimcore.extensions.bundles.handle_composer', $config['bundles']['handle_composer']);

        $container->setParameter('pimcore.assets.storage_operation_queue.enabled', $config['assets']['storage_operation_queue']['enabled']);
        $container->setParameter('pimcore.assets.storage_operation_queue.resolve_frontend_paths', $config['assets']['storage_operation_queue']['resolve_frontend_paths']);
        $container->setParameter('pimcore.assets.webdav.browser_plugin', $config['assets']['webdav']['browser_plugin']);
        $container->setParameter('pimcore.assets.image.thumbnails.pre_generate.definitions', $config['assets']['image']['thumbnails']['pre_generate']['definitions']);
        $container->setParameter('pimcore.assets.image.thumbnails.pre_generate.max_variants_per_config', $config['assets']['image']['thumbnails']['pre_generate']['max_variants_per_config']);

        if (!$container->hasParameter('pimcore.encryption.secret')) {
            $container->setParameter('pimcore.encryption.secret', $config['encryption']['secret']);
        }

        $container->setParameter('pimcore.tmp_store.unserialize_allowed_classes', $config['tmp_store']['unserialize_allowed_classes']);

        $container->setParameter('pimcore.security.session_token_allowed_classes', $config['security']['session_token_allowed_classes']);

        $container->setParameter('pimcore.translations.admin_translation_mapping', $config['translations']['admin_translation_mapping']);

        $container->setParameter('pimcore.web_profiler.toolbar.excluded_routes', $config['web_profiler']['toolbar']['excluded_routes']);

        $container->setParameter('pimcore.maintenance.housekeeping.cleanup_tmp_files_atime_older_than', $config['maintenance']['housekeeping']['cleanup_tmp_files_atime_older_than']);
        $container->setParameter('pimcore.maintenance.housekeeping.cleanup_profiler_files_atime_older_than', $config['maintenance']['housekeeping']['cleanup_profiler_files_atime_older_than']);
        $container->setParameter('pimcore.maintenance.housekeeping.cleanup_tmp_directories_older_than', $config['maintenance']['housekeeping']['cleanup_tmp_directories_older_than']);

        $container->setParameter('pimcore.documents.default_controller', $config['documents']['default_controller']);
        $container->setParameter('pimcore.documents.editables.link_sanitizer.strict', $config['documents']['editables']['link_sanitizer']['strict']);
        $container->setParameter('pimcore.documents.editables.link_sanitizer.blocked_url_schemes', $config['documents']['editables']['link_sanitizer']['blocked_url_schemes']);
        $container->setParameter('pimcore.documents.editables.link_sanitizer.block_unsafe_data_urls', $config['documents']['editables']['link_sanitizer']['block_unsafe_data_urls']);
        $container->setParameter('pimcore.documents.editables.embed_sanitizer.strict', $config['documents']['editables']['embed_sanitizer']['strict']);
        $container->setParameter('pimcore.documents.editables.unserialize_allowed_classes', $config['documents']['editables']['unserialize_allowed_classes']);
        $container->setParameter('pimcore.objects.link_sanitizer.strict', $config['objects']['link_sanitizer']['strict']);
        $container->setParameter('pimcore.objects.link_sanitizer.blocked_url_schemes', $config['objects']['link_sanitizer']['blocked_url_schemes']);
        $container->setParameter('pimcore.objects.link_sanitizer.block_unsafe_data_urls', $config['objects']['link_sanitizer']['block_unsafe_data_urls']);
        $container->setParameter('pimcore.objects.hydration_lock.disabled_for', $config['objects']['hydration_lock']['disabled_for']);
        $container->setParameter('pimcore.objects.block.unserialize_allowed_classes', $config['objects']['block']['unserialize_allowed_classes']);

        // object cache write handling (see Pimcore\Cache\Core\CoreCacheHandler)
        $container->setParameter('pimcore.cache.max_write_items', $config['cache']['max_write_items']);
        $container->setParameter('pimcore.cache.handle_cli', $config['cache']['handle_cli']);

        //twig security policy allowlist config
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.tags', $config['templating_engine']['twig']['sandbox_security_policy']['tags']);
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.filters', $config['templating_engine']['twig']['sandbox_security_policy']['filters']);
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.functions', $config['templating_engine']['twig']['sandbox_security_policy']['functions']);
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.blocked_classes', $config['templating_engine']['twig']['sandbox_security_policy']['blocked_classes']);
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.allowed_classes', $config['templating_engine']['twig']['sandbox_security_policy']['allowed_classes']);
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.blocked_functions', $config['templating_engine']['twig']['sandbox_security_policy']['blocked_functions']);
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.hard_blocked_methods', $config['templating_engine']['twig']['sandbox_security_policy']['hard_blocked_methods']);
        $container->setParameter('pimcore.templating.twig.sandbox_security_policy.hard_blocked_method_patterns', $config['templating_engine']['twig']['sandbox_security_policy']['hard_blocked_method_patterns']);

        // register pimcore config on container
        // TODO is this bad practice?
        // TODO only extract what we need as parameter?
        $container->setParameter('pimcore.config', $config);

        // telemetry - deliberately not configurable (see TelemetrySettings): the relay is a
        // first-party service at a known address, and cadence/outbox bounds must behave identically
        // everywhere. Published as parameters so each service keeps one seam tests can drive.
        // Reporting is gated by the instance identifier + product key, not by a setting.
        $container->setParameter('pimcore.telemetry.relay_endpoint', TelemetrySettings::RELAY_ENDPOINT);
        $container->setParameter('pimcore.telemetry.snapshot_interval_seconds', TelemetrySettings::SNAPSHOT_INTERVAL_SECONDS);
        $container->setParameter('pimcore.telemetry.snapshot_query_timeout_seconds', TelemetrySettings::SNAPSHOT_QUERY_TIMEOUT_SECONDS);
        $container->setParameter('pimcore.telemetry.spool.cap', TelemetrySettings::SPOOL_CAP);
        $container->setParameter('pimcore.telemetry.spool.ttl_days', TelemetrySettings::SPOOL_TTL_DAYS);
        $container->setParameter('pimcore.telemetry.spool.lease_seconds', TelemetrySettings::SPOOL_LEASE_SECONDS);

        $container->setParameter('pimcore.telemetry.main_domain', (string) ($config['general']['domain'] ?? ''));
        $container->setParameter('pimcore.telemetry.timezone', (string) ($config['general']['timezone'] ?? ''));

        // Registered here rather than via `_instanceof` in services.yaml: `_instanceof` only applies
        // to services defined in that same file, so a collector or usage provider shipped by another
        // bundle would never be tagged. These are the telemetry extension points, so they have to be
        // autoconfigured container-wide.
        $container->registerForAutoconfiguration(SnapshotCollectorInterface::class)
            ->addTag('pimcore.telemetry.snapshot_collector');
        $container->registerForAutoconfiguration(BundleUsageProviderInterface::class)
            ->addTag('pimcore.telemetry.bundle_usage_provider');
        $container->registerForAutoconfiguration(ReadOnlyValueAdapterInterface::class)
            ->addTag('pimcore.expression.read_only_value_adapter');

        $container->registerForAutoconfiguration(ReferenceTranslatorInterface::class)
            ->addTag('pimcore.classificationstore.reference_translator');

        $container->registerForAutoconfiguration(ConfigProviderInterface::class)
            ->addTag('pimcore.config.settings_store_copy_provider');

        // set default domain for router to main domain if configured
        // this will be overridden from the request in web context but is handy for CLI scripts
        $domain = $config['general']['domain'] ?? '';
        if ($domain) {
            // when not an env variable, check if the domain is valid
            if (
                !str_contains($domain, 'env_') &&
                !filter_var(idn_to_ascii($domain), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            ) {
                throw new InvalidArgumentException(sprintf('Invalid main domain name "%s"', $domain));
            }
            $container->setParameter('router.request_context.host', $config['general']['domain']);
        }

        $loader = new YamlFileLoader(
            $container,
            new FileLocator(__DIR__ . '/../../config')
        );

        $loader->load('services.yaml');
        $loader->load('services_routing.yaml');
        $loader->load('services_workflow.yaml');
        $loader->load('extensions.yaml');
        $loader->load('request_response.yaml');
        $loader->load('l10n.yaml');
        $loader->load('argument_resolvers.yaml');
        $loader->load('class_resolvers.yaml');
        $loader->load('implementation_factories.yaml');
        $loader->load('documents.yaml');
        $loader->load('event_listeners.yaml');
        $loader->load('templating.yaml');
        $loader->load('templating_twig.yaml');
        $loader->load('profiler.yaml');
        $loader->load('migrations.yaml');
        $loader->load('aliases.yaml');
        $loader->load('image_optimizers.yaml');
        $loader->load('maintenance.yaml');
        $loader->load('commands.yaml');
        $loader->load('cache.yaml');
        $loader->load('marshaller.yaml');
        $loader->load('message_handler.yaml');
        $loader->load('class_builder.yaml');
        $loader->load('serializer.yaml');
        $loader->load('cdn.yaml');

        if (false === $config['documents']['auto_provide_templates']) {
            $container->removeDefinition(ProjectTemplateProvider::class);
            $container->removeDefinition(BundleTemplateProvider::class);
        }
        $this->configureCdn($container, $config);
        $this->configureImplementationLoaders($container, $config);
        $this->configureModelFactory($container, $config);
        $this->configureClassResolvers($container, $config);
        $this->configureRouting($container, $config['routing']);
        $this->configureTranslations($container, $config['translations']);
        $this->configurePasswordHashers($container, $config);

        $container->setParameter('pimcore.workflow', $config['workflows']);

        $this->addContextRoutes($container, $config['context']);

        $container->registerAttributeForAutoconfiguration(
            AsAreabrick::class,
            static function (ChildDefinition $definition, AsAreabrick $attribute): void {
                $definition->addTag('pimcore.area.brick', ['id' => $attribute->id]);
            },
        );

        $container->setParameter(
            'pimcore_application_logger_db_min_level_or_list',
            $config['applicationlog']['loggers']['db']['min_level_or_list'] ?? Level::Debug
        );

        $container->setParameter(
            'pimcore_application_logger_db_max_level',
            $config['applicationlog']['loggers']['db']['max_level'] ?? Level::Emergency
        );

        $this->checkProductRegistration($config, $container);
    }

    private function configureCdn(ContainerBuilder $container, array $config): void
    {
        $container->setParameter('pimcore.cdn.base_url', $config['cdn']['base_url']);
        $container->setParameter('pimcore.cdn.excluded_paths', $config['cdn']['excluded_paths']);
        $container->setParameter('pimcore.cdn.image_optimizer_source_formats', $config['cdn']['image_optimizer_source_formats']);
        $container->setParameter('pimcore.cdn.fastly.api_token', $config['cdn']['fastly']['api_token']);
        $container->setParameter('pimcore.cdn.fastly.service_id', $config['cdn']['fastly']['service_id']);
        $container->setParameter('pimcore.cdn.fastly.api_base_url', $config['cdn']['fastly']['api_base_url']);

        // Public URL prefix for original assets: follows assets.frontend_prefixes.source
        // (what Asset::getFrontendFullPath() emits); path component only, '' falls back to
        // the documented /var/assets static-serving contract. See AssetWebPath.
        $sourcePrefix = (string) ($config['assets']['frontend_prefixes']['source'] ?? '');
        $sourcePrefixPath = parse_url($sourcePrefix, PHP_URL_PATH);
        $sourcePrefixPath = is_string($sourcePrefixPath) ? rtrim($sourcePrefixPath, '/') : '';
        $container->setParameter(
            'pimcore.cdn.original_asset_prefix',
            $sourcePrefixPath !== '' ? $sourcePrefixPath : AssetWebPath::DEFAULT_PREFIX
        );
    }

    private function configureModelFactory(ContainerBuilder $container, array $config): void
    {
        $service = $container->getDefinition(Factory::class);

        $classMapLoader = new Definition(ClassMapLoader::class, [$config['models']['class_overrides']]);
        $classMapLoader->setPublic(false);

        $classMapLoaderId = 'pimcore.model.factory.classmap_builder';
        $container->setDefinition($classMapLoaderId, $classMapLoader);

        $service->addMethodCall('addLoader', [new Reference($classMapLoaderId)]);
    }

    /**
     * Configure implementation loaders from config
     */
    private function configureImplementationLoaders(ContainerBuilder $container, array $config): void
    {
        $services = [
            EditableLoader::class => [
                'config' => $config['documents']['editables'],
                'prefixLoader' => DocumentEditablePrefixLoader::class,
            ],
            'pimcore.implementation_loader.object.data' => [
                'config' => $config['objects']['class_definitions']['data'],
                'prefixLoader' => PrefixLoader::class,
            ],
            'pimcore.implementation_loader.object.layout' => [
                'config' => $config['objects']['class_definitions']['layout'],
                'prefixLoader' => PrefixLoader::class,
            ],
            'pimcore.implementation_loader.asset.metadata.data' => [
                'config' => $config['assets']['metadata']['class_definitions']['data'],
                'prefixLoader' => PrefixLoader::class,
            ],
        ];

        // read config and add map/prefix loaders if configured - makes sure only needed objects are built
        // loaders are defined as private services as we don't need them outside the main type loader
        foreach ($services as $serviceId => $cfg) {
            $loaders = [];

            if ($cfg['config']['prefixes']) {
                $prefixLoader = new Definition($cfg['prefixLoader'], [$cfg['config']['prefixes']]);
                $prefixLoader->setPublic(false);

                $prefixLoaderId = $serviceId . '.prefix_loader';
                $container->setDefinition($prefixLoaderId, $prefixLoader);

                $loaders[] = new Reference($prefixLoaderId);
            }

            if ($cfg['config']['map']) {
                $classMapLoader = new Definition(ClassMapLoader::class, [$cfg['config']['map']]);
                $classMapLoader->setPublic(false);
                $classMapLoaderId = $serviceId . '.class_map_loader';
                $container->setDefinition($classMapLoaderId, $classMapLoader);
                $loaders[] = new Reference($classMapLoaderId);
            }

            $service = $container->getDefinition($serviceId);
            $service->setArguments([$loaders]);
        }
    }

    private function configureClassResolvers(ContainerBuilder $container, array $config): void
    {
        $container->setParameter('pimcore.documents.classes.map', $this->flattenConfigurationForClassResolver($config['documents']['type_definitions']));
        $container->setParameter('pimcore.assets.classes.map', $this->flattenConfigurationForClassResolver($config['assets']['type_definitions']));
    }

    private function configureRouting(ContainerBuilder $container, array $config): void
    {
        $container->setParameter(
            'pimcore.routing.static.locale_params',
            $config['static']['locale_params']
        );
    }

    private function configureTranslations(ContainerBuilder $container, array $config): void
    {
        $parameter = $config['debugging']['parameter'];

        // remove the listener as it isn't needed at all if it is disabled or the parameter is empty
        if (!$config['debugging']['enabled'] || empty($parameter)) {
            $container->removeDefinition(TranslationDebugListener::class);
        } else {
            $definition = $container->getDefinition(TranslationDebugListener::class);
            $definition->setArgument('$parameterName', $parameter);
        }
    }

    /**
     * Handle pimcore.security.password_hasher_factories mapping
     */
    private function configurePasswordHashers(ContainerBuilder $container, array $config): void
    {
        $definition = $container->findDefinition('pimcore.security.password_hasher_factory');

        $factoryMapping = [];
        foreach ($config['security']['password_hasher_factories'] as $className => $factoryConfig) {
            $factoryMapping[$className] = new Reference($factoryConfig['id']);
        }

        $definition->replaceArgument(1, $factoryMapping);
    }

    /**
     * Add context specific routes to context guesser
     */
    private function addContextRoutes(ContainerBuilder $container, array $config): void
    {
        $guesser = $container->getDefinition(PimcoreContextGuesser::class);

        foreach ($config as $context => $contextConfig) {
            $guesser->addMethodCall('addContextRoutes', [$context, $contextConfig['routes']]);
        }
    }

    /**
     * Allows us to prepend/modify configurations of different extensions
     */
    public function prepend(ContainerBuilder $container): void
    {
        $this->prependTwoFactorServerName($container);

        /*$securityConfigs = $container->getExtensionConfig('security');

        if (count($securityConfigs) > 1) {
            $this->setExtensionConfig($container, 'security', $securityConfigs);
        }*/
    }

    /**
     * Uses the main domain as default Google Authenticator server name. A `%router.request_context.host%`
     * default can't be used for this, as the scheb_two_factor config is resolved before this extension sets
     * that parameter from the main domain. An explicit `scheb_two_factor.google.server_name` takes precedence.
     */
    private function prependTwoFactorServerName(ContainerBuilder $container): void
    {
        $domain = '';
        foreach ($container->getExtensionConfig('pimcore') as $config) {
            // same semantics as the merged configuration: a later `domain: null` clears an earlier value
            if (is_array($config['general'] ?? null) && array_key_exists('domain', $config['general'])) {
                $domain = $config['general']['domain'];
            }
        }

        if (!is_string($domain) || $domain === '') {
            return;
        }

        $container->prependExtensionConfig('scheb_two_factor', ['google' => ['server_name' => $domain]]);
    }

    /**
     * Extract class definitions and prefixes if configuration has more than just a class definition
     */
    private function flattenConfigurationForClassResolver(array $configuration): array
    {
        $newConfiguration = [];

        if (isset($configuration['map'])) {
            foreach ($configuration['map'] as $type => $config) {
                if (isset($config['class'])) {
                    $newConfiguration[$type] = $config['class'];
                }
            }
        }

        return $newConfiguration;
    }

    private function checkProductRegistration(array $config, ContainerBuilder $container): void
    {
        $productIdentifier = $config['product_registration']['instance_identifier'] ?? null;
        $container->setParameter('pimcore.product_registration.instance_identifier', $productIdentifier);
        // Expose the product key as a parameter too: telemetry uses it as the symmetric secret to
        // encrypt batches for the relay (which looks the same key up by the instance identifier).
        $container->setParameter('pimcore.product_registration.product_key', $config['product_registration']['product_key'] ?? '');

        // Pimcore not installed — env vars are empty (fallback defaults), so skip
        // the product registration check when the install marker exists.
        if (file_exists(Installer::NEEDS_INSTALL_MARKER)) {
            return;
        }

        // Replace env placeholders in encryption secret to make sure we use the actual secret
        $encryptionSecret = $container->resolveEnvPlaceholders(
            $container->getParameter('pimcore.encryption.secret'),
            true
        );

        if (empty($encryptionSecret)) {
            throw new InvalidArgumentException(
                "`pimcore.encryption.secret` is not set.\n".
                'Run `vendor/bin/generate-defuse-key` to generate a secret and set it as container parameter ' .
                '`pimcore.encryption.secret`.'
            );
        }

        // Replace env placeholders in product identifier and product key
        $productIdentifier = $container->resolveEnvPlaceholders($productIdentifier, true);
        $productKey = $container->resolveEnvPlaceholders(
            $config['product_registration']['product_key'] ?? null,
            true
        );

        $registrationValidator = new Pimcore\ProductRegistration\RegistrationValidator(
            $encryptionSecret,
            $productIdentifier
        );

        $registrationValidator->validateProductKey($productKey);
    }
}
