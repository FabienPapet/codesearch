<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\McpServer;
use Symfony\Bundle\FrameworkBundle\Console\Application as FrameworkApplication;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Serveur MCP (Model Context Protocol) sur stdio.
 *
 * Lit des lignes JSON-RPC 2.0 sur STDIN et ecrit les reponses sur STDOUT
 * (une ligne JSON par reponse). Tout log diagnostique va sur STDERR : le
 * canal stdout est reserve au protocole, sinon le client MCP le interprete
 * comme du protocole et casse.
 *
 * Le kernel Symfony est initialise ici (application::boot) pour recuperer
 * le service App\Service\McpServer depuis le container.
 */
#[AsCommand(
    name: 'app:mcp',
    description: 'Serveur MCP (stdio) : exposer la recherche de code aux clients MCP (Claude Desktop, etc.).',
)]
final class McpCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $server = $this->makeServer();

        $this->installSigPipeHandler();

        while (($line = fgets(\STDIN)) !== false) {
            $response = $server->handle($line);
            if ($response !== null) {
                if (@fwrite(\STDOUT, $response . "\n") === false) {
                    break; // Client parti (pipe ferme) : arret propre.
                }
                @fflush(\STDOUT);
            }
        }

        return Command::SUCCESS;
    }

    /**
     * Recupere McpServer depuis le container : kernel de l'application
     * console si disponible, sinon kernel autonome (KERNEL_CLASS).
     */
    private function makeServer(): McpServer
    {
        $application = $this->getApplication();
        if ($application instanceof FrameworkApplication) {
            $kernel = $application->getKernel();
            $kernel->boot();

            return $this->fetchServer($kernel);
        }

        $kernelClass = (string) (getenv('KERNEL_CLASS') ?: Kernel::class);
        if (!class_exists($kernelClass)) {
            throw new \RuntimeException('Kernel introuvable (KERNEL_CLASS) : ' . $kernelClass);
        }

        /** @var KernelInterface $kernel */
        $kernel = new $kernelClass((string) (getenv('APP_ENV') ?: 'dev'), true);

        return $this->fetchServer($kernel);
    }

    private function fetchServer(KernelInterface $kernel): McpServer
    {
        /** @var McpServer $server */
        $server = $kernel->getContainer()->get(McpServer::class);

        return $server;
    }

    /**
     * SIGPIPE : si le client MCP ferme son pipe, fwrite echoue -> on sort
     * proprement au lieu de mourir avec le signal (si pcntl est disponible).
     */
    private function installSigPipeHandler(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(\SIGPIPE, static function (): never {
            exit(Command::SUCCESS);
        });
    }
}