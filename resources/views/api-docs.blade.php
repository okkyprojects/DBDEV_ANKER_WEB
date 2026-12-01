<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Anker API Docs</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui.css">
    <style>
        :root {
            --docs-primary: #0f172a;
            --docs-accent: #2563eb;
            --docs-muted: #94a3b8;
        }

        html {
            box-sizing: border-box;
            overflow-y: scroll;
        }

        *,
        *::before,
        *::after {
            box-sizing: inherit;
        }

        body {
            margin: 0;
            background: #f8fafc;
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }

        .docs-header {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--docs-primary);
            color: #fff;
            box-shadow: 0 1px 3px rgba(15, 23, 42, .25);
        }

        .docs-header__inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            max-width: 1460px;
            margin: 0 auto;
            padding: 12px 20px;
        }

        .docs-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .docs-brand__logo {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            border-radius: 8px;
            background: var(--docs-accent);
            font-weight: 700;
            font-size: 18px;
        }

        .docs-brand__title {
            display: block;
            font-size: 16px;
            font-weight: 600;
            line-height: 1.2;
        }

        .docs-brand__subtitle {
            display: block;
            font-size: 12px;
            color: var(--docs-muted);
        }

        .docs-header__link {
            padding: 8px 14px;
            border: 1px solid rgba(255, 255, 255, .25);
            border-radius: 6px;
            color: #fff;
            font-size: 13px;
            text-decoration: none;
            white-space: nowrap;
            transition: background .15s ease;
        }

        .docs-header__link:hover {
            background: rgba(255, 255, 255, .1);
        }

        .docs-error {
            max-width: 1460px;
            margin: 32px auto;
            padding: 16px 20px;
            border: 1px solid #fecaca;
            border-radius: 8px;
            background: #fef2f2;
            color: #991b1b;
        }

        /* Penyesuaian tampilan Swagger UI */
        .swagger-ui .topbar {
            display: none;
        }

        .swagger-ui .information-container.wrapper {
            padding-top: 8px;
        }

        .swagger-ui .info {
            margin: 32px 0 24px;
        }

        .swagger-ui .info .title {
            color: var(--docs-primary);
        }

        .swagger-ui .info table {
            margin: 8px 0 16px;
        }

        .swagger-ui .scheme-container {
            background: transparent;
            box-shadow: none;
            border-top: 1px solid #e2e8f0;
            border-bottom: 1px solid #e2e8f0;
        }

        .swagger-ui .opblock-tag {
            border-bottom: 1px solid #e2e8f0;
        }

        .swagger-ui .opblock {
            border-radius: 6px;
            box-shadow: none;
        }

        .swagger-ui .filter .operation-filter-input {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
        }

        @media (max-width: 640px) {
            .docs-brand__subtitle {
                display: none;
            }
        }
    </style>
</head>
<body>
    <header class="docs-header">
        <div class="docs-header__inner">
            <div class="docs-brand">
                <span class="docs-brand__logo">A</span>
                <div>
                    <span class="docs-brand__title">Anker API</span>
                    <span class="docs-brand__subtitle">Dokumentasi REST API (OpenAPI 3)</span>
                </div>
            </div>
            <a class="docs-header__link" href="{{ route('api.docs.spec') }}" download="swagger.json">Unduh swagger.json</a>
        </div>
    </header>

    <div id="swagger-ui"></div>

    <script src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.17.14/swagger-ui-bundle.js"></script>
    <script>
        (function () {
            const specUrl = @json(route('api.docs.spec'));
            const apiUrl = @json(url('/api'));
            const container = document.getElementById('swagger-ui');

            fetch(specUrl, { cache: 'no-store' })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json();
                })
                .then(function (spec) {
                    // Server pertama selalu mengarah ke host yang sedang membuka halaman ini
                    const others = (spec.servers || []).filter(function (server) {
                        return server.url !== '/api' && server.url !== apiUrl;
                    });
                    spec.servers = [{ url: apiUrl, description: 'Server ini' }].concat(others);

                    window.ui = SwaggerUIBundle({
                        spec: spec,
                        dom_id: '#swagger-ui',
                        deepLinking: true,
                        persistAuthorization: true,
                        displayRequestDuration: true,
                        docExpansion: 'list',
                        filter: true,
                        defaultModelsExpandDepth: 0,
                        defaultModelExpandDepth: 2,
                        showExtensions: true,
                        showCommonExtensions: true,
                        requestInterceptor: function (request) {
                            // Laravel hanya mengembalikan error validasi sebagai JSON jika header Accept ada
                            const hasAccept = Object.keys(request.headers).some(function (key) {
                                return key.toLowerCase() === 'accept';
                            });
                            if (!hasAccept) {
                                request.headers['accept'] = 'application/json';
                            }
                            return request;
                        },
                    });
                })
                .catch(function (error) {
                    container.innerHTML = '<p class="docs-error">Gagal memuat <code>swagger.json</code>: ' + error.message + '</p>';
                });
        })();
    </script>
</body>
</html>
