<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Mot de passe temporaire — NexusSchool</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0; background: #f4f6f8; color: #1f2937; }
        main { max-width: 760px; margin: 4rem auto; padding: 2rem; background: #fff; border-radius: 12px; box-shadow: 0 8px 24px rgba(0,0,0,.08); }
        h1 { margin-top: 0; font-size: 1.5rem; }
        .notice { padding: .75rem 1rem; border-left: 4px solid #d97706; background: #fffbeb; margin: 1rem 0; }
        .secret { font-size: 1.25rem; font-weight: 700; letter-spacing: .04em; padding: 1rem; background: #f9fafb; border: 1px solid #d1d5db; border-radius: 8px; word-break: break-all; }
        .meta { color: #4b5563; }
    </style>
</head>
<body>
<main>
    <h1>Mot de passe temporaire — Administrateur d’établissement</h1>

    <p class="meta">
        Établissement : <strong>{{ $schoolName }}</strong><br>
        Compte : <strong>{{ $targetEmail }}</strong>
    </p>

    <div class="notice">
        Ce mot de passe temporaire est affiché <strong>une seule fois</strong>. Copiez-le maintenant et transmettez-le de manière sécurisée à l’administrateur concerné. Il ne sera plus affiché après fermeture ou rechargement de cette page.
    </div>

    <p>Le mot de passe temporaire précédent (s’il existait) n’est plus valide. À la première connexion, l’administrateur devra définir son propre mot de passe avant d’accéder à l’espace de l’établissement.</p>

    <div class="secret" aria-label="Mot de passe temporaire">{{ $password }}</div>

    <p class="meta">Ce mot de passe n’est pas envoyé par e-mail/SMS et n’est pas enregistré en clair.</p>
</main>
</body>
</html>
