<?php

declare(strict_types=1);

namespace Ultra\Mapper_Compiler;

use Ultra\CodeGeneration\PhpCode;
use Ultra\Mapper\Exception\DenormalizationException;
use Ultra\Mapper\Path;

class MethodBodyBuilder
{
    /**
     * @var string[]
     */
    private array $statements = [];

    private ?string $returnExpr = null;

    public function __construct(
        private VariableScope $scope = new VariableScope(),
        public readonly bool $collectErrors = false,
    ) {}

    /**
     * Add a statement to the method body (without a trailing semicolon).
     */
    public function addStatement(string $code): void
    {
        $this->statements[] = rtrim($code, '; ') . ';';
    }

    public function beginErrorCollection(): ?string
    {
        if (!$this->collectErrors) {
            return null;
        }

        $errors = $this->newVariable();
        $this->addStatement("{$errors} = []");

        return $errors;
    }

    public function catchingErrors(string $errors): string
    {
        $exception = DenormalizationException::class;
        $body = PhpCode::from($this->getCode())->indent();

        return <<<PHP
            try {
            {$body}
            } catch (\\{$exception} \$error) {
                \$context->collect({$errors}, \$error);
            }
            PHP;
    }

    public function throwCollectedErrors(?string $errors): void
    {
        if (null === $errors) {
            return;
        }

        $exception = DenormalizationException::class;
        $this->addStatement(<<<PHP
            if ({$errors}) {
                throw \\{$exception}::fromErrors({$errors});
            }
            PHP);
    }

    public function requireArray(string $dataVar, Path $path): void
    {
        $exception = DenormalizationException::class;
        $this->addStatement(<<<PHP
            if (!is_array({$dataVar})) {
                throw \\{$exception}::atPath('Expected array', {$path->generateRuntimeContextCall()});
            }
            PHP);
    }

    public function newVariable(): string
    {
        return $this->scope->newVariable();
    }

    /**
     * Add a blank line for readability.
     */
    public function addBlankLine(): void
    {
        $this->statements[] = '';
    }

    /**
     * Add a comment line.
     */
    public function addComment(string $comment): void
    {
        $this->statements[] = '// ' . $comment;
    }

    /**
     * Set the return expression for the method (without the 'return' keyword).
     */
    public function setReturn(string $expr): void
    {
        $this->returnExpr = $expr;
    }

    /**
     * Get the full method body as a string, including the return statement if set.
     */
    public function getCode(): string
    {
        $lines = $this->statements;
        if (null !== $this->returnExpr) {
            if ([] !== $lines && '' !== end($lines)) {
                $lines[] = '';
            }
            $lines[] = 'return ' . rtrim($this->returnExpr, '; ') . ';';
        }

        return implode("\n", $lines);
    }

    public function newScope(): self
    {
        return new self($this->scope, $this->collectErrors);
    }
}
