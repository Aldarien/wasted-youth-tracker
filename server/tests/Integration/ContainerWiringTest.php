<?php

namespace Zieren\WYT\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Zieren\WYT\Application\Action\GetConfigAction;
use Zieren\WYT\Application\Action\GetIndex;
use Zieren\WYT\Application\Action\GetReadinessAction;
use Zieren\WYT\Application\Action\PostIndex;
use Zieren\WYT\Application\Action\PostRxAction;
use Zieren\WYT\Infrastructure\Http\App;

class ContainerWiringTest extends TestCase
{
    /**
     * PHP-DI leaves an optional constructor parameter at its default unless a definition names it,
     * so a forgotten definition fails silently in production (the time-up actions never ran).
     */
    public function testNoActionIsLeftWithoutAnOptionalCollaborator(): void
    {
        $container = App::create(dirname(__DIR__, 2) . '/bootstrap')->getContainer();
        $this->assertNotNull($container);
        $source = dirname(__DIR__, 2) . '/src/Application/Action';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ($files as $file) {
            $name = substr($file->getPathname(), strlen($source) + 1, -4);
            $class = substr(GetIndex::class, 0, -strlen('GetIndex')) . str_replace('/', chr(92), $name);
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                if (!$parameter->isOptional() || !$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }
                $property = $reflection->getProperty($parameter->getName());
                $this->assertNotNull($property->getValue($container->get($class)), "$class::\${$parameter->getName()}");
                $checked++;
            }
        }
        $this->assertGreaterThan(0, $checked);
    }

    public function testAdminActionsAreResolvable(): void
    {
        $app = App::create(dirname(__DIR__, 2) . '/bootstrap');
        $container = $app->getContainer();

        $this->assertInstanceOf(GetIndex::class, $container->get(GetIndex::class));
        $this->assertInstanceOf(PostIndex::class, $container->get(PostIndex::class));
        $this->assertInstanceOf(GetReadinessAction::class, $container->get(GetReadinessAction::class));
        $this->assertInstanceOf(GetConfigAction::class, $container->get(GetConfigAction::class));
        $this->assertInstanceOf(PostRxAction::class, $container->get(PostRxAction::class));
    }
}
