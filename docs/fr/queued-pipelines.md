# Pipelines en file d'attente

Pour dispatcher un pipeline vers la queue, ajoutez `shouldBeQueued()`.

```php
JobPipeline::make([
    ProcessVideo::class,
    GenerateThumbnails::class,
    NotifyUser::class,
])
    ->send(new VideoContext(video: $video))
    ->shouldBeQueued()
    ->run();
```

## Fonctionnement interne

1. Le contexte est validé pour la sérialisabilité (échec rapide).
2. La première étape est encapsulée dans un `PipelineStepJob` et dispatchée vers la queue.
3. Quand la première étape se termine, le `PipelineStepJob` suivant est dispatché automatiquement.
4. Cela continue jusqu'à ce que toutes les étapes soient exécutées.

Chaque job en queue transporte le manifest complet du pipeline (contexte, liste des étapes, progression). N'importe quel worker peut donc prendre en charge n'importe quelle étape, sans état externe à gérer.

## Retries

Les étapes des pipelines en queue utilisent `tries = 1` par défaut. Cela empêche la ré exécution d'étapes déjà complétées après un crash de worker. Si vous avez besoin de retries, utilisez [`retry()` et `backoff()`](per-step-configuration.md) sur l'étape.

## Timeouts

Une étape qui dépasse son timeout est traitée comme une étape en échec : les hooks et callbacks d'échec s'exécutent, la `FailStrategy` s'applique (compensation comprise) et le slot `maxConcurrent()` est libéré. Laravel tue ensuite le worker et le wrapper arrive dans `failed_jobs`. Cela nécessite l'extension `pcntl`. L'étape interrompue peut avoir fait une partie de son travail et n'est pas compensée elle même, gardez donc ses effets idempotents.

Un worker qui meurt sans timeout (mémoire épuisée, `kill -9`, panne serveur) ne déclenche **pas** la compensation. C'est aussi le cas d'un `retry_after` plus court que l'étape : Laravel signale les deux par `MaxAttemptsExceededException`, et l'étape d'origine peut encore être en cours. Gardez un `retry_after` supérieur à votre plus long timeout et surveillez `failed_jobs`.

## Interactions avec la queue

Les étapes qui utilisent le trait `InteractsWithQueue` de Laravel se comportent ainsi dans un pipeline, en mode synchrone comme en queue.

| Appel | Effet |
|-------|-------|
| `$this->fail($exception)` | L'étape échoue avec cette exception au retour de `handle()`. Elle n'est pas retentée. |
| `$this->release($delay)` | Non supporté. L'étape échoue avec `UnsupportedQueueInteraction`. |
| `$this->delete()` | Aucun effet. L'étape se termine normalement. |

La méthode `middleware()` et la propriété `$tries` d'une classe d'étape sont ignorées. Configurez l'étape avec `retry()`, `backoff()` et `timeout()`.

## Sérialisation

Tout ce qui voyage avec le pipeline doit être sérialisable.

- **Propriétés du contexte.** Validées avant le premier dispatch, puis à nouveau avant le dispatch de chaque étape suivante. Toutes les propriétés sont vérifiées, privées et héritées comprises, ainsi que les valeurs imbriquées dans des tableaux ou des objets. Closures, ressources et classes anonymes déclenchent une exception `ContextSerializationFailed` qui nomme la propriété. Quand une étape laisse le contexte non sérialisable, l'exécution passe par le chemin d'échec : compensation sous `StopAndCompensate`, puis `onFailure`, `onComplete`, `PipelineCompleted`, libération du slot de concurrence, et `ContextSerializationFailed` dans `failed_jobs`. Les jobs de compensation transporteraient le même contexte et ne pourraient pas non plus être mis en queue : ils s'exécutent donc inline, dans le worker qui a détecté le problème.
- **Closures de condition** (via `when()` / `unless()`). Encapsulées dans `SerializableClosure`. Les variables capturées via `use` doivent aussi être sérialisables.
- **Closures de hooks et callbacks de cycle de vie.** Même contrainte. Voir [Hooks de cycle de vie](lifecycle-hooks.md#notes-sur-le-mode-en-file-dattente).

Quand le prédicat ou le callback a besoin d'un état externe, chargez cet état dans une étape antérieure et lisez le depuis le contexte plutôt que de le capturer via `use`.

## Valeur de retour en mode queue

Les exécutions en queue retournent toujours `null` car l'exécution est reportée aux workers. Toute closure `->return()` est ignorée en mode queue. Voir [Valeurs de retour](return-values.md).

## Compensation en mode queue

Sous `FailStrategy::StopAndCompensate`, les jobs de compensation sont dispatchés en `Bus::chain` lors d'un échec. La chaîne s'arrête à la première compensation qui lève (divergence documentée avec le best effort synchrone). Voir [Pattern Saga](saga-compensation.md).
