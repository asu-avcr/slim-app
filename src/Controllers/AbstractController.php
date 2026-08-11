<?php

namespace SlimApp\Controllers;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\Twig;
use Opis\JsonSchema\{Validator,Errors\ErrorFormatter};
use Firebase\JWT\JWT;



#[\AllowDynamicProperties]
abstract class AbstractController
// Abstract page controller object.
{
    protected const REQUIRED_CONTAINERS = ['log'];

    protected ContainerInterface $container;
    protected ?object $config;

    // constructor receives container instance
    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
        $this->config = $container->get('config');

        // load required containers
        foreach (static::REQUIRED_CONTAINERS as $c) {
            if ($container->has($c))
                $this->{$c} = $container->get($c);
            else
                throw new \RuntimeException("Missing required container '{$c}' - did you provide configuration for it?");
        }
    }


    abstract public static function routes(\Slim\App $app);
    // definition of controller routes must be given by each descendant


    public static function cron(ContainerInterface $container)
    // Run cron tasks.
    {
        $obj = new static($container);
        //$obj->cron_task();
    }


    protected function browser_prefered_language(array $available_languages, string $http_accept_language, string $default_language, array $replacements=[]): string
    // Detect preffered browser language that matches the available set of localizatons.
    // https://gist.github.com/Xeoncross/dc2ebf017676ae946082
    // Params:
    //   $available_languages - set of supported languages (RFC 1766), eg. ['en','cs']
    //   $http_accept_language - the content of HTTP 'Accepl-Language' header, eg. 'en-US,en;q=0.9,zh-CN;q=0.8,zh;q=0.7'
    //   $default_language - default language to use if the is no match between $available_languages and $http_accept_language
    //   $replacements - optional mapping from RFC-1766, eg. $replacements=['cs'=>'cz'] replaces 'cs' by 'cz' in the result
    // Returns:
    //   a string with a language tag
    {
        $available_languages = array_flip($available_languages);
        $langs = array();
        preg_match_all('~([\w-]+)(?:[^,\d]+([\d.]+))?~', strtolower($http_accept_language), $matches, PREG_SET_ORDER);
        foreach($matches as $match) {
            list($a, $b) = explode('-', $match[1]) + array('', '');
            $value = isset($match[2]) ? (float) $match[2] : 1.0;
            if(isset($available_languages[$match[1]])) {
                $langs[$match[1]] = $value;
                continue;
            }
            if(isset($available_languages[$a])) {
                $langs[$a] = $value - 0.1;
            }
        }
        arsort($langs);
        $lang = key($langs) ?? $default_language;
        return $replacements[$lang] ?? $lang;
    }


    public function language_redirect(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    // Detect preffered browser language and redirect to the locale URI.
    // https://gist.github.com/Xeoncross/dc2ebf017676ae946082
    {
        // detect language, change cs->cz
        $lang = 'en';//$this->browser_prefered_language(['cs','en'], $_SERVER["HTTP_ACCEPT_LANGUAGE"], 'en');
        if ($lang == 'cs') $lang = 'cz';

        // redirect to the login page
        return $response
            ->withHeader('Location', "/$lang")
            ->withStatus(302);  // 302-found
    }


    protected function validate_data(object $data, string $schema_file, &$errors = NULL): bool
    // Validate the data against the given schema.
    // $data: data object
    // $schema_file: a file containing json schema for the request (relative to schemas folder)
    // $errors: on output, any errors from the validator are stored in the given variable as an array
    {
        $schema_file = realpath($schema_file);
        if (!$schema_file || !is_file($schema_file)) throw new \RuntimeException("Schema file $schema_file not found.");
        if (!$data instanceof \stdClass) throw new \InvalidArgumentException('data shall be provided as a stdClass object');

        $schema_json = file_get_contents($schema_file);
        if ($schema_json === FALSE) throw new \RuntimeException("Schema file $schema_file cannot be read.");

        $validator = new Validator();
        $validation_result = $validator->validate(
            $data, $schema_json
        );

        if (!$validation_result->isValid()) {
            $errors = (new ErrorFormatter())->format($validation_result->error());
        }

        return (bool) $validation_result->isValid();
    }


    protected function make_url(string $path): string
    // Compile an absolute URL from the configured canonical application base URL.
    {
        $base_url = $this->config?->get('application.base_url');

        // require one trusted origin instead of deriving it from request headers
        if (!is_string($base_url) || $base_url === '') {
            throw new \RuntimeException('Missing required application.base_url configuration for absolute URL generation.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $base_url) === 1) {
            throw new \RuntimeException('Invalid application.base_url configuration.');
        }

        $base_parts = parse_url($base_url);
        $valid_scheme = filter_var($base_url, FILTER_VALIDATE_URL) !== FALSE
            && is_array($base_parts)
            && isset($base_parts['scheme'])
            && in_array(strtolower($base_parts['scheme']), ['http', 'https'], TRUE);
        $valid_host = is_array($base_parts)
            && isset($base_parts['host'])
            && $base_parts['host'] !== '';
        $has_forbidden_parts = is_array($base_parts)
            && (isset($base_parts['user'])
                || isset($base_parts['pass'])
                || isset($base_parts['query'])
                || isset($base_parts['fragment']));

        if (!$valid_scheme || !$valid_host || $has_forbidden_parts) {
            throw new \RuntimeException('Invalid application.base_url configuration.');
        }

        // accept only application-relative paths so callers cannot replace the configured origin
        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $path) === 1) {
            throw new \InvalidArgumentException('URL path must be application-relative.');
        }

        return rtrim($base_url, '/') . '/' . ltrim($path, '/');
    }


    protected function jwt_encode_data(array $data, string $secret, string $algorithm='HS256'): string
    // Create JWT token containing given data.
    {
        return JWT::encode($data, $secret, $algorithm);
    }


    protected function response_json(ResponseInterface $response, array $data): ResponseInterface
    // Respond with JSON data.
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(200);
    }

    
    protected function response_400_invalid(ResponseInterface $response, ?Twig $view, \Exception $e): ResponseInterface
    // Respond with 400-invalid.
    // If $report_error is set, report the error by email.
    // If $view is set, render error webpage.
    {
        if ($view) $view->render($response, 'http-errors/http-400-invalid.twig.html', []);
        return $response->withStatus(400);
    }


    protected function response_400_invalid_json(ResponseInterface $response, string $error, ?array $details=NULL): ResponseInterface
    // Respond with 400-invalid with application/json content type.
    // $error is a short string description of the error.
    // $details is an array with optional content.
    {
        $data = ['result' => FALSE, 'error' => $error];
        if ($details) $data['details'] = $details;

        $response->getBody()->write(
            json_encode($data, JSON_THROW_ON_ERROR)
        );

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(400);
    }


    protected function response_401_unauthorized(ResponseInterface $response): ResponseInterface
    // Respond with 401-unauthorized.
    // No page content is provided.
    {
        $response->getBody()->write('Unauthorized');
        return $response->withStatus(401);
    }


    protected function response_404_not_found(ResponseInterface $response, ?Twig $view=NULL): ResponseInterface
    // Respond with 404-not-found.
    // No page content is provided.
    {
        if ($view) $view->render($response, 'http-errors/http-404-notfound.twig.html', []);
        return $response->withStatus(404);
    }


    protected function response_410_gone(ResponseInterface $response, ?Twig $view=NULL): ResponseInterface
    // Respond with 410-gone.
    // If $view is set, render error webpage.
    {
        if ($view) $view->render($response, 'http-errors/http-410-gone.twig.html', []);
        return $response->withStatus(410);
    }


    protected function response_429_too_many(ResponseInterface $response, ?Twig $view=NULL): ResponseInterface
    // Respond with 410-gone.
    // If $view is set, render error webpage.
    {
        if ($view) $view->render($response, 'http-errors/http-429-too-many-requests.twig.html', []);
        return $response->withStatus(429);
    }


    protected function response_500_server_error(ResponseInterface $response, ?Twig $view, \Throwable $e): ResponseInterface
    // Respond with 500-server-error and report the error by email.
    // If $view is set, render error webpage.
    {
        if ($view) {
            $view->render($response, 'http-errors/http-500-server-error.twig.html', [
                'debug' => $this->config->debug,
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        } else {
            $debug_info = "\n\n" . ($this->config->debug ? $e->getMessage() . "\n\n" . $e->getTraceAsString() : NULL);
            $response->getBody()->write('Internal Application Error' . $debug_info);
        }
        return $response->withStatus(500);
    }

}
