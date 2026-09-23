<?php

namespace SlimApp;

use DI\Container;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Middleware\ErrorMiddleware;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;


abstract class SlimApp
// Abstract main application class.
{
    const CONFIG_FILE = NULL;
    const CONFIG_SCHEMA = NULL;
    const TWIG_TEMPLATES_DIR = NULL;
    const SERVICE_LOGGING_CLASS = '\SlimApp\Services\LoggingService';
    const SERVICE_MAIL_CLASS = '\SlimApp\Services\MailService';
    const SERVICE_CONFIG_CLASS = '\SlimApp\Services\ConfigService';
    const SERVICE_DB_CLASS = '\SlimApp\Services\DatabaseService';
    const SERVICE_LDAP_CLASS = '\SlimApp\Services\LdapService';
    const SERVICE_CACHE_CLASS = '\SlimApp\Services\CacheService';
    const SERVICE_CURL_CLASS = '\SlimApp\Services\CurlService';

    protected \Slim\App $application;


    public static function create(bool $run = TRUE): static
    // Create the application.
    {
        return new static($run);
    }


    public function __construct(bool $run = TRUE)
    // Set up the application.
    {
        // create container (using PHP-DI) and application
        $container = new Container();
        $this->application = AppFactory::createFromContainer($container);

        $this->setup_services($container);
        $this->setup_twig($this->application);

        $this->routes($this->application);
        $this->middleware($this->application);

        // add error handling last so Slim executes it as the outermost middleware
        $this->setup_error_handler($this->application);

        // keep the original front-controller behavior unless construction-only mode is requested
        if ($run) $this->run();
    }


    public function application_get(): \Slim\App
    // Return the configured Slim application for in-process handling or inspection.
    {
        return $this->application;
    }


    public function run(): void
    // Run the configured Slim application using the active server request.
    {
        $this->application->run();
    }


    protected function setup_services(Container $container)
    // Set up and integrate services.
    {
        // add config servics to the container
        $container->set('config', function () {
            return new (static::SERVICE_CONFIG_CLASS)(
                static::CONFIG_FILE,
                static::CONFIG_SCHEMA ?? 'default'
            );
        });

        $config = $container->get('config');

        // add logging service to the container
        $container->set('log', function () use ($container, $config) {
            return new (static::SERVICE_LOGGING_CLASS)($config->subsection('logging'));
        });

        // add the bounded outbound HTTP client to every application
        $container->set('curl', function () use ($config) {
            return new (static::SERVICE_CURL_CLASS)($config->subsection('curl'));
        });

        // add mail service to the container
        if ($config->get('mail') !== NULL) {
            $container->set('mail', function () use ($container, $config) {
                return new (static::SERVICE_MAIL_CLASS)($config->subsection('mail'));
            });
        }

        // add database service to the container
        if ($config->get('database') !== NULL) {
            $container->set('db', function () use ($container, $config) {
                return new (static::SERVICE_DB_CLASS)($config->subsection('database'));
            });
        }

        // add ldap service to the container
        if ($config->get('ldap') !== NULL) {
            $container->set('ldap', function () use ($container, $config) {
                return new (static::SERVICE_LDAP_CLASS)($config->subsection('ldap'));
            });
        }

        // add cache service to the container
        if ($config->get('cache') !== NULL) {
            $container->set('cache', function () use ($container, $config) {
                return new (static::SERVICE_CACHE_CLASS)($config->subsection('cache'));
            });
        }

        // add additional application services to the container
        $services = $this->services();
        foreach ($services as $name=>$service) {
            $container->set($name, function () use ($container, $config, $service) {
                return new ($service)($container, $config);
            });
        }
    }


    protected function setup_error_handler(\Slim\App $app)
    // Set up the outermost application error boundary.
    {
        $config = $app->getContainer()->get('config');
        $debug = $config->debug;

        // add error handling middleware
        $error_middleware = $app->addErrorMiddleware($debug, !$debug, TRUE);
        $this->configure_error_handlers($app, $error_middleware);
    }


    protected function configure_error_handlers(\Slim\App $app, ErrorMiddleware $error_middleware): void
    // Default framework behavior for route misses: render the built-in not-found template.
    // Projects may override this to customize 404, 405, etc.
    {
        $twig = Twig::create(__DIR__ . '/../templates', ['cache' => FALSE]);

        $error_middleware->setErrorHandler(
            HttpNotFoundException::class,
            function (
                Request $request,
                \Throwable $exception,
                bool $displayErrorDetails,
                bool $logErrors,
                bool $logErrorDetails
            ) use ($app, $twig): Response {
                $response = $app->getResponseFactory()->createResponse(404);
                return $twig->render($response, 'http-errors/http-404-notfound.twig.html', []);
            }
        );
    }


    protected function setup_twig(\Slim\App $app)
    // Set up and integrate Twig template engine.
    {
        if(!static::TWIG_TEMPLATES_DIR) return;
        
        $config = $app->getContainer()->get('config');
        $debug = $config->debug;

        // create Twig template engine
        $twig = Twig::create(static::TWIG_TEMPLATES_DIR, ['cache'=>FALSE, 'debug'=>$debug]);

        // define application filters
        $filters = $this->twig_filters();

        // define application filters
        $functions = $this->twig_functions();

        // define translation filter
        $functions['i18n'] = function ($context, $string) {
            $lang = $context['lang'] ?? 'cz';
            $i18n = $context['i18n'] ?? []; 
            return $i18n[$string][$lang] ?? '[['.$string.']]';
        };

        // define variable dump filter
        $filters['dump'] = function ($value) {
            return print_r($value,TRUE);
        };

        // add filters to Twig
        foreach($filters as $name=>$function) {
            $fct = new \ReflectionFunction($function);
            $twig->getEnvironment()->addFilter(
                new \Twig\TwigFilter($name, $function, ['needs_context'=>$fct->getNumberOfRequiredParameters()==2])
            );
        }

        // add functions to Twig
        foreach($functions as $name=>$function) {
            $fct = new \ReflectionFunction($function);
            $twig->getEnvironment()->addFunction(
                new \Twig\TwigFunction($name, $function, ['needs_context'=>$fct->getNumberOfRequiredParameters()==2])
            );
        }

        // add Twig middleware
        $app->add(TwigMiddleware::create($app, $twig));
    }


    protected function services(): array
    // Add application services.
    {
        return [];
        // template: ['myservice' => MyService::class];
    }

    protected function twig_filters(): array
    // Define custom Twig processing filters.
    // (descendats may override)
    {
        return [];
    }

    protected function twig_functions(): array
    // Define custom Twig processing functions.
    // (descendats may override)
    {
        return [];
    }

    protected function routes(\Slim\App $app)
    // Define application routes.
    // (descendats may override)
    {
        $app->get('/', function ($request, $response)
        // Return the default health-style response.
        {
            $response->getBody()->write('OK');
            return $response;
        });    
    }

    protected function middleware(\Slim\App $app)
    // Add application global middleware.
    {
        // do not add any default middleware
        // template: $app->add(Middleware\BodyJsonParserMiddleware::create($app));
    }


}
