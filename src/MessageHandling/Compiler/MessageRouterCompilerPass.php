<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler;

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\MessageHandling\Async\AsyncHandlerProxy;
use Ultra\MessageHandling\Attribute\Advice;
use Ultra\MessageHandling\Attribute\AdvicePhase;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\MessageHandling\Attribute\MatchResult;
use Ultra\MessageHandling\Attribute\MultiDispatch;
use Ultra\MessageHandling\Attribute\SingleDispatch;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\MessageContextPropagator;
use Ultra\MessageHandling\MessageContextPropagatorInterface;
use Ultra\MessageHandling\ProceedResult;
use Ultra\MessageHandling\QueueExtension;
use Ultra\MessageHandling\TagNames;
use Ultra\MessageHandling_Compiler\Handler\AdviceCollector;
use Ultra\MessageHandling_Compiler\Handler\AdviceDefinition;
use Ultra\MessageHandling_Compiler\Handler\AdviceType;
use Ultra\MessageHandling_Compiler\Handler\CompileTimeHandlerMatchContext;
use Ultra\MessageHandling_Compiler\Handler\DispatchPlanRenderer;
use Ultra\MessageHandling_Compiler\Handler\HandlerClassGenerator;
use Ultra\MessageHandling_Compiler\Handler\HandlerDescriptor;
use Ultra\MessageHandling_Compiler\Handler\HandlerDescriptorFactory;
use Ultra\MessageHandling_Compiler\Routing\ContextualRouterDependencyResolver;
use Ultra\MessageHandling_Compiler\Routing\MessageRouterGenerator;
use Ultra\MessageHandling_Compiler\Routing\RouterDescriptor;
use Ultra\Messages\Attribute\MessageType;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;

/**
 * Unified Symfony DI compiler pass that generates compiled router classes for
 * any interface tagged with ultra.message_router.
 *
 * Flow:
 *  1. Discover routers: find definitions tagged $routerTag; each carries interface FQCN metadata.
 *     Reflect on the interface to find #[SingleDispatch] or #[MultiDispatch] on a method.
 *     Build RouterDescriptor list.
 *
 *  2. Discover handlers: find all services/resources tagged $handlerTag. Service-tagged
 *     definitions are regular handlers, resource-tagged definitions are self handlers.
 *     Build a flat pool of handler descriptors and their reflection methods.
 *
 *  3. For each router, match handlers via the descriptor's matcher closure:
 *     - SingleDispatch: enforce one handler per message class
 *     - MultiDispatch: match compatible methods against each concrete tagged message, sort by priority
 *
 *  4. Build ContextualRouterDependencyResolver from the discovered routers, mapping each
 *     router service ID (and its aliases) to its generated contextual wrapper class name.
 *
 *  5. For each router, generate per-handler service classes,
 *     generate thin router class, register services.
 */
final class MessageRouterCompilerPass implements CompilerPassInterface
{
    /** @var list<HandlerDescriptor> */
    public private(set) array $handlers = [];

    /** @var array<string, string> Handler key to generated service ID. */
    private array $generatedHandlers = [];

    public function __construct(
        private readonly string $outputDir,
    ) {}

    public function hasRoute(HandlerDescriptor $handler): bool
    {
        return isset($this->generatedHandlers[$handler->key()]);
    }

    public function process(ContainerBuilder $container): void
    {
        $this->handlers = [];
        $this->generatedHandlers = [];
        $this->ensureMessageContextPropagator($container);
        $asyncSenderChannels = QueueExtension::senderChannels($container);

        // ── Step 1: Discover router interfaces ────────────────────────────────
        /** @var array<string, array{descriptor: RouterDescriptor, baseName: string, outputDir: string}> $routers */
        $routers = [];

        /** @var array<string, array{descriptor: RouterDescriptor, baseName: string, wrapperClass: string}> $interfaceDescriptors keyed by interface FQCN */
        $interfaceDescriptors = [];

        foreach ($container->findTaggedServiceIds(TagNames::ROUTER) as $serviceId => $tags) {
            foreach ($tags as $tagAttributes) {
                $interfaceName = $tagAttributes['interface'] ?? $serviceId;

                if (!is_string($interfaceName) || !interface_exists($interfaceName)) {
                    continue;
                }

                if (!isset($interfaceDescriptors[$interfaceName])) {
                    $classRef = $container->getReflectionClass($interfaceName); // trigger class loading for better error messages
                    assert(null !== $classRef, 'Tagged router and handler classes must be reflectable.');
                    $descriptor = $this->buildRouterDescriptor($classRef);
                    if (null === $descriptor) {
                        continue;
                    }

                    $shortName = substr($interfaceName, (int) strrpos($interfaceName, '\\') + 1);

                    $interfaceDescriptors[$interfaceName] = [
                        'descriptor' => $descriptor,
                        'baseName' => 'Compiled' . $shortName,
                        'wrapperClass' => MessageRouterGenerator::wrapperClassName($interfaceName, $this->outputDir),
                    ];
                }

                $routerOutputDir =
                    rtrim($this->outputDir, '/')
                    . '/'
                    . substr($interfaceName, (int) strrpos($interfaceName, '\\') + 1);
                $routers[$serviceId] = [
                    'descriptor' => $interfaceDescriptors[$interfaceName]['descriptor'],
                    'baseName' => $interfaceDescriptors[$interfaceName]['baseName'],
                    'outputDir' => $routerOutputDir,
                ];
            }
        }

        if ([] === $routers) {
            return;
        }

        // ── Step 4 (early): Build contextual wrapper mapping for all routers ─────
        $wrapperClassByServiceId = $this->buildWrapperClassMapping($routers, $interfaceDescriptors, $container);
        $resolver = new ContextualRouterDependencyResolver($wrapperClassByServiceId);

        // ── Steps 3 + 5: Match handlers, generate per-handler services + router ──
        $adviceCollector = new AdviceCollector($this->collectAdviceDefinitions($container));
        $descriptorFactory = new HandlerDescriptorFactory($adviceCollector);
        $this->handlers = $this->buildHandlerPool($container, $descriptorFactory);
        $expressionResolvers = [$resolver, new Handler\MessageContextDependencyResolver()];
        $handlerClassGenerator = new HandlerClassGenerator(renderer: new DispatchPlanRenderer($expressionResolvers));
        $routerGenerator = new MessageRouterGenerator();

        // Generate shared contextual wrapper classes file
        $wrappersFilePath = $this->generateWrappersFile($routerGenerator, $interfaceDescriptors);

        $asyncMessages = [];
        foreach ($routers as $serviceId => [
            'descriptor' => $descriptor,
            'baseName' => $baseName,
            'outputDir' => $routerOutputDir,
        ]) {
            // Skip compilation for synthetic services (e.g. test doubles).
            // Their wrapper is still generated via the shared wrappers file,
            // but the service itself is not replaced.
            $existingDef = $container->hasDefinition($serviceId) ? $container->getDefinition($serviceId) : null;
            if (null !== $existingDef && $existingDef->isSynthetic()) {
                continue;
            }

            $routes = $descriptor->isSingleDispatch
                ? $this->matchSingleDispatch($descriptor, $container)
                : $this->matchMultiDispatch($descriptor, $container);

            // Generate per-handler service classes and build simplified route map
            $handlerOutputDir = $routerOutputDir . '/handlers';

            /** @var array<class-string, list<string>|string> $routeMap */
            $routeMap = [];

            /** @var array<string, Reference> $routerLocatorRefs handler service IDs for router's locator */
            $routerLocatorRefs = [];

            foreach ($routes as $messageClass => $handlers) {
                $handlerServiceIds = [];
                foreach ($handlers as $handler) {
                    if (null !== $handler->async) {
                        $asyncMessages[$messageClass] = $handler->async->route;
                    }

                    // A handler shared by several routers has a single execution route.
                    $handlerKey = $handler->key();
                    $this->generatedHandlers[$handlerKey] ??= $this->generateHandlerService(
                        $handler,
                        $handlerClassGenerator,
                        $adviceCollector,
                        $expressionResolvers,
                        $handlerOutputDir,
                        $wrappersFilePath,
                        $container,
                        $asyncSenderChannels,
                    );
                    $id = $this->generatedHandlers[$handlerKey];
                    $handlerServiceIds[] = $id;
                    $routerLocatorRefs[$id] ??= new Reference($id);
                }

                $routeMap[$messageClass] = $descriptor->isSingleDispatch ? $handlerServiceIds[0] : $handlerServiceIds;
            }

            ['className' => $generatedClass, 'filePath' => $filePath] = $routerGenerator->generate(
                $baseName,
                $descriptor,
                $routeMap,
                $routerOutputDir,
            );

            $routerDef = new Definition($generatedClass, [
                new ServiceLocatorArgument($routerLocatorRefs),
                new Reference(MessageContextPropagatorInterface::class),
            ]);
            $routerDef->setFile($filePath)->setPublic(true);
            $container->setDefinition($serviceId, $routerDef);
        }

        if ($container->hasDefinition(QueueExtension::MESSAGE_TYPES)) {
            $this->compileMessageTypes($container, $asyncMessages);
        }
    }

    /** @param array<class-string, string> $routes One representative route per concrete message. */
    private function compileMessageTypes(ContainerBuilder $container, array $routes): void
    {
        $classes = [];
        $names = [];
        foreach ($routes as $class => $route) {
            $reflection = $container->getReflectionClass($class);
            assert(null !== $reflection, 'Routed messages must be reflectable.');
            $attributes = $reflection->getAttributes(MessageType::class, \ReflectionAttribute::IS_INSTANCEOF);
            $name = 1 === count($attributes) ? $attributes[0]->newInstance()->name : '';
            if ('' === trim($name)) {
                throw new \LogicException(sprintf(
                    'Async route "%s" requires exactly one non-empty persistent message name on "%s".',
                    $route,
                    $class,
                ));
            }
            if (isset($classes[$name])) {
                throw new \LogicException(sprintf(
                    'Duplicate async message type "%s": "%s" and "%s".',
                    $name,
                    $classes[$name],
                    $class,
                ));
            }
            $classes[$name] = $class;
            $names[$class] = $name;
        }

        $container->getDefinition(QueueExtension::MESSAGE_TYPES)->setArguments([$classes, $names]);
    }

    /**
     * @return list<HandlerDescriptor>
     */
    private function buildHandlerPool(ContainerBuilder $container, HandlerDescriptorFactory $descriptorFactory): array
    {
        $handlerPool = [];
        $taggedClasses =
            $container->findTaggedServiceIds(TagNames::HANDLER)
            + $container->findTaggedResourceIds(TagNames::SELF_HANDLER);

        foreach ($taggedClasses as $serviceId => $tags) {
            $definition = $container->getDefinition($serviceId);
            $class = $definition->getClass() ?? $serviceId;

            if (!class_exists($class)) {
                continue;
            }

            $classRef = $container->getReflectionClass($class);
            assert(null !== $classRef, 'Tagged router and handler classes must be reflectable.');
            $isSelfHandler = $definition->hasTag(TagNames::SELF_HANDLER);

            foreach ($tags as $tag) {
                $methodName = $tag['method'] ?? null;
                if (!$methodName || !is_string($methodName)) {
                    throw new \LogicException(sprintf(
                        'Service "%s" tagged as "%s" must have a "method" attribute.',
                        $serviceId,
                        TagNames::HANDLER,
                    ));
                }
                $handlerPool[] = $descriptorFactory->create(
                    $isSelfHandler ? HandlerDescriptor::SELF_SERVICE_ID : $serviceId,
                    $class,
                    $classRef->getMethod($methodName),
                );
            }
        }

        return $handlerPool;
    }

    /**
     * Generate a handler service class and register it in the container.
     *
     * @param list<HandlerDependencyExpressionResolverInterface> $expressionResolvers
     * @param array<string, string> $asyncSenderChannels
     * @return string The handler service ID
     */
    private function generateHandlerService(
        HandlerDescriptor $handler,
        HandlerClassGenerator $handlerClassGenerator,
        AdviceCollector $adviceCollector,
        array $expressionResolvers,
        string $outputDir,
        string $wrappersFilePath,
        ContainerBuilder $container,
        array $asyncSenderChannels,
    ): string {
        $baseName =
            'Handler_'
            . (string) preg_replace('/[^A-Za-z0-9_]/', '_', $handler->serviceId)
            . '_'
            . $handler->method->getName();

        ['className' => $className, 'filePath' => $filePath] = $handlerClassGenerator->generate(
            $baseName,
            $handler,
            $outputDir,
            $wrappersFilePath,
        );

        // Build per-handler locator references
        $handlerLocator = new LocatorReferenceCollector($expressionResolvers);
        $handlerLocator->addHandlerDependencies($handler);

        $handlerServiceId = 'ultra.handler.' . $className;

        $handlerDef = new Definition($className, [
            new ServiceLocatorArgument($handlerLocator->toLocatorReferences()),
        ]);
        $handlerDef->setFile($filePath)->setPublic(false);

        if (null !== $handler->async) {
            // Self handlers can share generated code but need distinct enqueue proxies.
            if (HandlerDescriptor::SELF_SERVICE_ID === $handler->serviceId) {
                $handlerServiceId .= '.' . hash('xxh128', $handler->messageClass);
            }

            $handlerDef->addTag(TagNames::ASYNC_HANDLER, ['route' => $handler->async->route]);
            $container->setDefinition($handlerServiceId . '.original', $handlerDef);

            $proxyDef = new Definition(AsyncHandlerProxy::class, [
                new Reference($this->asyncSenderServiceId($handler->async->channel, $asyncSenderChannels)),
                $handler->async->route,
            ]);

            // Collect dispatch-phase advices for this handler
            $dispatchContext = new CompileTimeHandlerMatchContext(
                $handler->method,
                $handler->messageClass,
                true,
                HandlerDescriptor::SELF_SERVICE_ID === $handler->serviceId,
                AdvicePhase::Dispatch,
            );
            $dispatchAdvices = $adviceCollector->collect($dispatchContext);

            if ([] !== $dispatchAdvices) {
                $proxyServiceId = $handlerServiceId . '.proxy';
                $container->setDefinition($proxyServiceId, $proxyDef);

                // The proxy's __invoke(object $message, MessageContext $context)
                // takes the context as a dep — resolved to $c by MessageContextDependencyResolver.
                $proxyMethod = new \ReflectionMethod(AsyncHandlerProxy::class, '__invoke');
                $dispatchHandler = new HandlerDescriptor(
                    serviceId: $proxyServiceId,
                    method: $proxyMethod,
                    depServiceIds: [MessageContext::class],
                    advices: $dispatchAdvices,
                    className: AsyncHandlerProxy::class,
                    returnsVoid: true,
                    messageClass: $handler->messageClass,
                );

                $dispatchBaseName = $baseName . '_dispatch';
                ['className' => $dispatchClassName, 'filePath' => $dispatchFilePath] = $handlerClassGenerator->generate(
                    $dispatchBaseName,
                    $dispatchHandler,
                    $outputDir,
                    $wrappersFilePath,
                );

                $dispatchLocator = new LocatorReferenceCollector($expressionResolvers);
                $dispatchLocator->addHandlerDependencies($dispatchHandler);

                $dispatchDef = new Definition($dispatchClassName, [
                    new ServiceLocatorArgument($dispatchLocator->toLocatorReferences()),
                ]);
                $dispatchDef->setFile($dispatchFilePath)->setPublic(false);
                $container->setDefinition($handlerServiceId, $dispatchDef);
            } else {
                // No dispatch advices: use the bare proxy directly
                $container->setDefinition($handlerServiceId, $proxyDef);
            }
        } else {
            $container->setDefinition($handlerServiceId, $handlerDef);
        }

        return $handlerServiceId;
    }

    /**
     * @return list<AdviceDefinition>
     */
    private function collectAdviceDefinitions(ContainerBuilder $container): array
    {
        $adviceDefinitions = [];
        foreach ($container->findTaggedServiceIds(TagNames::ASPECT) as $aspectServiceId => $tags) {
            $class = $container->getDefinition($aspectServiceId)->getClass();
            assert(null !== $class, 'Aspect services must declare their class.');
            $refClass = $container->getReflectionClass($class);
            assert(null !== $refClass, 'Aspect service classes must be reflectable.');
            foreach ($refClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $methodRef) {
                foreach ($methodRef->getAttributes(Advice::class, \ReflectionAttribute::IS_INSTANCEOF) as $attr) {
                    $advice = $attr->newInstance();
                    $adviceType = AdviceType::fromAttribute($advice);
                    $returnsContextPatch = $this->assertValidAdviceMethod($class, $methodRef, $adviceType);
                    $matcher = $advice->matcher;
                    $configId = $tags[0]['matcherConfig'] ?? null;
                    $config = null;
                    if (is_string($configId) && $container->hasParameter($configId)) {
                        $config = $container->getParameter($configId);
                        if (!is_array($config)) {
                            throw new \LogicException(sprintf(
                                'Matcher configuration "%s" must be an array.',
                                $configId,
                            ));
                        }
                    } elseif (is_string($configId) && $container->initialized($configId)) {
                        // Only share objects already supplied at build time.
                        $config = [$configId => $container->get($configId)];
                    }
                    if (null !== $config) {
                        $matcher = static fn(HandlerMatchContext $context): ?MatchResult => ($advice->matcher)(
                            $context,
                            $config,
                        );
                    }
                    $adviceDefinitions[] = new AdviceDefinition(
                        $adviceType,
                        $advice->priority,
                        $class,
                        $methodRef->getName(),
                        $aspectServiceId,
                        $matcher,
                        $returnsContextPatch,
                    );
                }
            }
        }

        return $adviceDefinitions;
    }

    private function assertValidAdviceMethod(string $class, \ReflectionMethod $methodRef, AdviceType $type): bool
    {
        $returnType = $methodRef->getReturnType();

        if (AdviceType::Around === $type) {
            if ($returnType instanceof \ReflectionNamedType && 'mixed' === $returnType->getName()) {
                return false;
            }

            if (
                !$returnType instanceof \ReflectionNamedType
                || $returnType->isBuiltin()
                || ProceedResult::class !== $returnType->getName()
            ) {
                throw new \LogicException(sprintf(
                    'Around advice "%s::%s" must declare return type "%s".',
                    $class,
                    $methodRef->getName(),
                    ProceedResult::class,
                ));
            }

            return false;
        }

        if (null === $returnType) {
            return false;
        }

        if ($returnType instanceof \ReflectionNamedType) {
            if ($returnType->isBuiltin()) {
                return match ($returnType->getName()) {
                    'void' => false,
                    'array' => true,
                    default => throw new \LogicException(sprintf(
                        '%s advice "%s::%s" must declare no return type, "void", or return type "array" (optionally nullable).',
                        $type->name,
                        $class,
                        $methodRef->getName(),
                    )),
                };
            }

            throw new \LogicException(sprintf(
                '%s advice "%s::%s" must declare no return type, "void", or return type "array" (optionally nullable).',
                $type->name,
                $class,
                $methodRef->getName(),
            ));
        }

        if ($returnType instanceof \ReflectionUnionType) {
            $hasArray = false;

            foreach ($returnType->getTypes() as $namedType) {
                if (!$namedType instanceof \ReflectionNamedType) {
                    throw new \LogicException(sprintf(
                        '%s advice "%s::%s" must declare no return type, "void", or return type "array" (optionally nullable).',
                        $type->name,
                        $class,
                        $methodRef->getName(),
                    ));
                }

                // @mago-expect analysis:redundant-condition
                if ($namedType->isBuiltin()) {
                    if ('array' === $namedType->getName()) {
                        $hasArray = true;

                        continue;
                    }

                    if ('null' !== $namedType->getName()) {
                        throw new \LogicException(sprintf(
                            '%s advice "%s::%s" must declare no return type, "void", or return type "array" (optionally nullable).',
                            $type->name,
                            $class,
                            $methodRef->getName(),
                        ));
                    }
                }

                // @mago-expect analysis:impossible-condition
                if (!$namedType->isBuiltin()) {
                    throw new \LogicException(sprintf(
                        '%s advice "%s::%s" must declare no return type, "void", or return type "array" (optionally nullable).',
                        $type->name,
                        $class,
                        $methodRef->getName(),
                    ));
                }
            }

            if ($hasArray) {
                return true;
            }
        }

        throw new \LogicException(sprintf(
            '%s advice "%s::%s" must declare no return type, "void", or return type "array" (optionally nullable).',
            $type->name,
            $class,
            $methodRef->getName(),
        ));
    }

    /**
     * Reflect on an interface to find #[SingleDispatch] or #[MultiDispatch] on a method.
     */
    private function buildRouterDescriptor(\ReflectionClass $reflection): ?RouterDescriptor
    {
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $singleAttrs = $method->getAttributes(SingleDispatch::class);
            $multiAttrs = $method->getAttributes(MultiDispatch::class);

            if ([] !== $singleAttrs) {
                $attr = $singleAttrs[0]->newInstance();
                $params = $method->getParameters();
                $firstParam = $params[0] ?? null;

                return new RouterDescriptor(
                    interfaceName: $reflection->getName(),
                    methodName: $method->getName(),
                    firstParamName: $firstParam?->getName() ?? 'message',
                    returnsVoid: $this->methodReturnsVoid($method),
                    matcher: $attr->matcher,
                    isSingleDispatch: true,
                    messageTag: null,
                    noHandlerExceptionClass: $attr->noHandlerExceptionClass,
                );
            }

            if ([] !== $multiAttrs) {
                $attr = $multiAttrs[0]->newInstance();
                $params = $method->getParameters();
                $firstParam = $params[0] ?? null;

                return new RouterDescriptor(
                    interfaceName: $reflection->getName(),
                    methodName: $method->getName(),
                    firstParamName: $firstParam?->getName() ?? 'event',
                    returnsVoid: $this->methodReturnsVoid($method),
                    matcher: $attr->matcher,
                    isSingleDispatch: false,
                    messageTag: $attr->messageTag,
                    noHandlerExceptionClass: $attr->noHandlerExceptionClass,
                );
            }
        }

        return null;
    }

    /**
     * Match handlers for SingleDispatch routers.
     *
     * @return array<class-string, array{0: HandlerDescriptor}>
     */
    private function matchSingleDispatch(RouterDescriptor $descriptor, ContainerBuilder $container): array
    {
        /** @var array<class-string, array{0: HandlerDescriptor}> $handlers */
        $handlers = [];

        foreach ($this->handlers as $handler) {
            $message = $container->getReflectionClass($handler->messageClass);
            assert(null !== $message, 'Routed messages must be reflectable.');
            $match = ($descriptor->matcher)($handler->method, $message);
            if (null === $match) {
                continue;
            }

            $messageClass = $handler->messageClass;
            if (isset($handlers[$messageClass])) {
                throw new \LogicException(sprintf(
                    'Duplicate handler for message "%s": already registered by service "%s", cannot also register "%s".',
                    $messageClass,
                    $handlers[$messageClass][0]->serviceId,
                    $handler->serviceId,
                ));
            }

            $handlers[$messageClass] = [$handler->withPriority($match->priority)];
        }

        return $handlers;
    }

    /**
     * Match handlers for MultiDispatch routers using is_a() polymorphic routing.
     *
     * @return array<class-string, list<HandlerDescriptor>>
     */
    private function matchMultiDispatch(RouterDescriptor $descriptor, ContainerBuilder $container): array
    {
        /** @var array<class-string, list<HandlerDescriptor>> $routes */
        $routes = [];

        assert(null !== $descriptor->messageTag, 'Multi-dispatch routers must declare a message resource tag.');
        foreach (array_keys($container->findTaggedResourceIds($descriptor->messageTag)) as $resourceServiceId) {
            $definition = $container->getDefinition($resourceServiceId);
            $messageClass = $definition->getClass() ?? $resourceServiceId;

            /** @var list<HandlerDescriptor> $matchedHandlers */
            $matchedHandlers = [];

            $message = $container->getReflectionClass($messageClass);
            assert(null !== $message, 'Tagged messages must be reflectable.');
            $messageClass = $message->name;
            foreach ($this->handlers as $handler) {
                if (!is_a($messageClass, $handler->messageClass, true)) {
                    continue;
                }

                $match = ($descriptor->matcher)($handler->method, $message);
                if (null !== $match) {
                    $matchedHandlers[] = $handler->withPriority($match->priority);
                }
            }

            usort($matchedHandlers, static function (HandlerDescriptor $left, HandlerDescriptor $right): int {
                $priority = $right->priority <=> $left->priority;
                if (0 !== $priority) {
                    return $priority;
                }

                $service = $left->serviceId <=> $right->serviceId;
                if (0 !== $service) {
                    return $service;
                }

                return $left->method->getName() <=> $right->method->getName();
            });

            $routes[$messageClass] = $matchedHandlers;
        }

        return $routes;
    }

    /**
     * Generate a shared PHP file containing all contextual wrapper classes.
     *
     * Each handler class file will require_once this file so the wrappers
     * are available when handler methods reference them.
     *
     * @param array<string, array{descriptor: RouterDescriptor, baseName: string, wrapperClass: string}> $interfaceDescriptors
     */
    private function generateWrappersFile(MessageRouterGenerator $generator, array $interfaceDescriptors): string
    {
        $wrapperClassToDescriptor = [];
        foreach ($interfaceDescriptors as ['descriptor' => $descriptor, 'wrapperClass' => $wrapperClass]) {
            $wrapperClassToDescriptor[$wrapperClass] = $descriptor;
        }

        $filePath = rtrim($this->outputDir, '/') . '/_contextual_wrappers.php';
        $generator->generateWrappersFile($wrapperClassToDescriptor, $filePath);

        return $filePath;
    }

    /**
     * Build a mapping from router service IDs (and their aliases) to contextual
     * wrapper class names. This is used by the dependency resolver to wrap
     * router dependencies with context propagation at the call site.
     *
     * Uses both the compiled routers (from $routers) and the full set of known
     * interface descriptors to also cover services registered under a router
     * interface FQCN without the ROUTER tag (e.g. synthetic test doubles).
     *
     * @param array<string, array{descriptor: RouterDescriptor, baseName: string, outputDir: string}>    $routers
     * @param array<string, array{descriptor: RouterDescriptor, baseName: string, wrapperClass: string}> $interfaceDescriptors
     *
     * @return array<string, string>
     */
    private function buildWrapperClassMapping(
        array $routers,
        array $interfaceDescriptors,
        ContainerBuilder $container,
    ): array {
        // Build a lookup from interface FQCN → wrapper class name
        $wrapperByInterface = [];
        foreach ($interfaceDescriptors as $interfaceName => ['wrapperClass' => $wrapperClass]) {
            $wrapperByInterface[$interfaceName] = $wrapperClass;
        }

        $mapping = [];

        // Map compiled router service IDs
        foreach ($routers as $serviceId => ['descriptor' => $descriptor]) {
            $mapping[$serviceId] = $wrapperByInterface[$descriptor->interfaceName];
        }

        // Map any service whose ID matches a known router interface FQCN.
        // This covers cases where a test double or decorator is registered
        // directly under the interface name without the ROUTER tag.
        foreach ($container->getDefinitions() as $defId => $definition) {
            if (!(!isset($mapping[$defId]) && isset($wrapperByInterface[$defId]))) {
                continue;
            }

            $mapping[$defId] = $wrapperByInterface[$defId];
        }

        // Also map aliases that point to known router services or interface names
        foreach ($container->getAliases() as $aliasId => $alias) {
            $target = (string) $alias;
            if (isset($mapping[$target]) && !isset($mapping[$aliasId])) {
                $mapping[$aliasId] = $mapping[$target];
            }
        }

        return $mapping;
    }

    /**
     * @param array<string, string> $channels
     */
    private function asyncSenderServiceId(string $channel, array $channels): string
    {
        if (!isset($channels[$channel])) {
            throw new \LogicException(sprintf('No async message sender is registered for channel "%s".', $channel));
        }

        return $channels[$channel];
    }

    private function ensureMessageContextPropagator(ContainerBuilder $container): void
    {
        if ($container->has(MessageContextPropagatorInterface::class)) {
            return;
        }

        $container->setDefinition(MessageContextPropagatorInterface::class, new Definition(MessageContextPropagator::class, [
            $container->has(ClockInterface::class)
                ? new Reference(ClockInterface::class)
                : new Definition(SystemClock::class),
        ]));
    }

    private function methodReturnsVoid(\ReflectionMethod $method): bool
    {
        $returnType = $method->getReturnType();

        return $returnType instanceof \ReflectionNamedType && 'void' === $returnType->getName();
    }
}
