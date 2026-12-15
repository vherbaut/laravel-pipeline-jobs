# Référence API

Catalogue complet des symboles publics exposés par le package.

## Table des matières

- [JobPipeline](#jobpipeline)
- [Step](#step)
- [PipelineBuilder](#pipelinebuilder)
- [PendingPipelineDispatch](#pendingpipelinedispatch)
- [Trait InteractsWithPipeline](#trait-interactswithpipeline)
- [Contrat CompensableJob](#contrat-compensablejob)
- [FailureContext](#failurecontext)
- [Enum FailStrategy](#enum-failstrategy)
- [PipelineContext](#pipelinecontext)
- [PipelineManifest](#pipelinemanifest)
- [Facade Pipeline](#facade-pipeline)
- [PipelineFake](#pipelinefake)
- [Exceptions](#exceptions)
- [Events](#events)

## `JobPipeline`

| Méthode | Retour | Description |
|---------|--------|-------------|
| `make(array $jobs = [])` | `PipelineBuilder` | Créer un nouveau builder de pipeline, optionnellement avec un tableau de classes de job. |
| `dispatch(array $jobs = [])` | `PendingPipelineDispatch` | Comme `make()`, mais le pipeline s'exécute automatiquement quand le wrapper retourné sort de la portée. Voir [dispatch-verb.md](dispatch-verb.md). |
| `listen(string $eventClass, array $jobs, ?Closure $send = null)` | `void` | Enregistrer un pipeline comme event listener en un seul appel. |
| `parallel(array $jobs)` | `ParallelStepGroup` | Construire un groupe parallèle (classes ou `StepDefinition`) à placer dans un tableau `make([...])`. Voir [parallel-steps.md](parallel-steps.md). |
| `nest(PipelineBuilder\|PipelineDefinition $pipeline, ?string $name = null)` | `NestedPipeline` | Envelopper un sous pipeline à placer dans un tableau `make([...])`. Voir [pipeline-nesting.md](pipeline-nesting.md). |
| `branch(Closure $selector, array $branches, ?string $name = null)` | `ConditionalBranch` | Construire une branche conditionnelle à placer dans un tableau `make([...])`. Voir [conditional-branching.md](conditional-branching.md). |

## `Step`

Fabriques de l'API tableau. Chacune retourne un objet valeur à placer dans un tableau `JobPipeline::make([...])`.

| Méthode | Retour | Description |
|---------|--------|-------------|
| `make(string $jobClass)` | `StepDefinition` | Une étape sans condition. Chaînez `withCompensation()`, `onQueue()`, `onConnection()`, `sync()`, `retry()`, `backoff()`, `timeout()` sur le résultat. |
| `when(Closure $condition, string $jobClass)` | `StepDefinition` | Une étape qui ne s'exécute que si la condition retourne une valeur vraie. |
| `unless(Closure $condition, string $jobClass)` | `StepDefinition` | Une étape qui ne s'exécute que si la condition retourne une valeur fausse. |
| `branch(Closure $selector, array $branches, ?string $name = null)` | `ConditionalBranch` | Identique à `JobPipeline::branch()`. |

## `PipelineBuilder`

| Méthode | Retour | Description |
|---------|--------|-------------|
| `step(string $jobClass)` | `static` | Ajouter une étape au pipeline. |
| `when(Closure $condition, string $jobClass)` | `static` | Ajouter une étape qui ne s'exécute que si la condition (évaluée contre le contexte en direct) retourne une valeur vraie. La condition doit être sérialisable en mode queue. |
| `unless(Closure $condition, string $jobClass)` | `static` | Ajouter une étape qui ne s'exécute que si la condition (évaluée contre le contexte en direct) retourne une valeur fausse. La condition doit être sérialisable en mode queue. |
| `compensateWith(string $jobClass)` | `static` | Assigner un job de compensation à la dernière étape ajoutée. |
| `onFailure(FailStrategy\|Closure $strategyOrCallback)` | `static` | Surcharge union. Passer une énumération `FailStrategy` pour définir la stratégie saga (`StopImmediately` défaut, `StopAndCompensate`, `SkipAndContinue`). Passer une `Closure(?PipelineContext, \Throwable): void` pour enregistrer un callback d'échec au niveau pipeline. Emplacements de stockage orthogonaux. Appeler les deux enregistre les deux. |
| `beforeEach(Closure $hook)` | `static` | Enregistrer un hook par étape (sémantique append) invoqué avant chaque étape non ignorée. Signature : `Closure(StepDefinition, ?PipelineContext): void`. Voir [lifecycle-hooks-fr.md](lifecycle-hooks.md). |
| `afterEach(Closure $hook)` | `static` | Enregistrer un hook par étape (sémantique append) invoqué après chaque étape réussie. Signature : `Closure(StepDefinition, ?PipelineContext): void`. |
| `onStepFailed(Closure $hook)` | `static` | Enregistrer un hook par étape (sémantique append) invoqué quand une étape ou un hook lève une exception. Signature : `Closure(StepDefinition, ?PipelineContext, \Throwable): void`. Se déclenche avant le branchement `FailStrategy`. |
| `onSuccess(Closure $callback)` | `static` | Enregistrer un callback au niveau pipeline (last-write-wins) déclenché une fois sur succès terminal. Signature : `Closure(?PipelineContext): void`. Se déclenche sous `SkipAndContinue` même quand des étapes intermédiaires ont échoué. |
| `onComplete(Closure $callback)` | `static` | Enregistrer un callback au niveau pipeline (last-write-wins) déclenché après `onSuccess` ou `onFailure` sur les deux branches terminales. Signature : `Closure(?PipelineContext): void`. |
| `addStep(StepDefinition $step)` | `static` | Ajouter une `StepDefinition` déjà construite (via `Step::make()`, `Step::when()` ou `Step::unless()`). |
| `parallel(array $jobs)` | `static` | Ajouter un groupe parallèle. Voir [parallel-steps.md](parallel-steps.md). |
| `addParallelGroup(ParallelStepGroup $group)` | `static` | Ajouter un groupe construit avec `JobPipeline::parallel()`. |
| `nest(PipelineBuilder\|PipelineDefinition $pipeline, ?string $name = null)` | `static` | Ajouter un sous pipeline. Voir [pipeline-nesting.md](pipeline-nesting.md). |
| `addNestedPipeline(NestedPipeline $nested)` | `static` | Ajouter un sous pipeline construit avec `JobPipeline::nest()`. |
| `branch(Closure $selector, array $branches, ?string $name = null)` | `static` | Ajouter une branche conditionnelle. Voir [conditional-branching.md](conditional-branching.md). |
| `addConditionalBranch(ConditionalBranch $branch)` | `static` | Ajouter une branche construite avec `JobPipeline::branch()` ou `Step::branch()`. |
| `onQueue(string $queue)` | `static` | Queue de la dernière étape ajoutée. Voir [per-step-configuration.md](per-step-configuration.md). |
| `onConnection(string $connection)` | `static` | Connexion de queue de la dernière étape ajoutée. |
| `sync()` | `static` | Exécuter la dernière étape ajoutée en ligne, dans le worker qui l'atteint, au sein d'un pipeline en queue. |
| `retry(int $retry)` | `static` | Nombre de nouvelles tentatives de la dernière étape ajoutée (0 ou plus). |
| `backoff(int $backoff)` | `static` | Secondes entre deux tentatives de la dernière étape ajoutée (0 ou plus). |
| `timeout(int $timeout)` | `static` | Timeout en secondes de la dernière étape ajoutée (1 ou plus). |
| `defaultQueue(string $queue)` | `static` | Queue de toutes les étapes qui n'en fixent pas. |
| `defaultConnection(string $connection)` | `static` | Connexion de toutes les étapes qui n'en fixent pas. |
| `defaultRetry(int $retry)` | `static` | Tentatives de toutes les étapes qui n'en fixent pas. |
| `defaultBackoff(int $backoff)` | `static` | Backoff de toutes les étapes qui n'en fixent pas. |
| `defaultTimeout(int $timeout)` | `static` | Timeout de toutes les étapes qui n'en fixent pas. |
| `rateLimit(string\|Closure $keyOrResolver, int $max, int $perSeconds)` | `static` | Autoriser au plus `$max` exécutions par `$perSeconds` pour la clé, vérifié à l'admission. Lève `PipelineThrottled` quand le quota est épuisé. Voir [rate-limiting-concurrency.md](rate-limiting-concurrency.md). |
| `maxConcurrent(string\|Closure $keyOrResolver, int $limit)` | `static` | Autoriser au plus `$limit` exécutions en cours pour la clé. Lève `PipelineConcurrencyLimitExceeded` quand la limite est atteinte. |
| `dispatchEvents()` | `static` | Dispatcher `PipelineStepCompleted`, `PipelineStepFailed` et `PipelineCompleted`. Voir [pipeline-events.md](pipeline-events.md). |
| `reverse()` | `static` | Retourner un nouveau builder dont l'ordre des étapes extérieures est inversé. Voir [reverse-pipelines.md](reverse-pipelines.md). |
| `send(PipelineContext\|Closure $context)` | `static` | Définir le contexte (instance ou closure pour résolution différée). |
| `shouldBeQueued()` | `static` | Marquer le pipeline pour une exécution asynchrone en file d'attente. |
| `return(Closure $callback)` | `static` | Enregistrer une closure qui transforme le contexte final en la valeur retournée par `run()`. Synchrone uniquement. Ignorée en mode queue. |
| `build()` | `PipelineDefinition` | Construire une définition de pipeline immuable à partir de l'état actuel du builder. |
| `run()` | `mixed` | Construire et exécuter le pipeline. Retourne le résultat de la closure `->return()` quand enregistrée, sinon le `PipelineContext` final (ou `null`). Toujours `null` en mode queue. |
| `toListener()` | `Closure` | Convertir le pipeline en closure d'event listener. |
| `getContext()` | `PipelineContext\|Closure\|null` | Récupérer le contexte actuellement configuré. |

`PipelineBuilder::resolveStepConfigs()` est publique pour l'usage interne du package et marquée `@internal`. Elle ne fait pas partie de l'API publique.

## `PendingPipelineDispatch`

Retourné par `JobPipeline::dispatch()` et `Pipeline::dispatch()`. Il relaie toutes les méthodes de configuration de `PipelineBuilder` (`step`, `addStep`, `parallel`, `addParallelGroup`, `nest`, `addNestedPipeline`, `branch`, `addConditionalBranch`, `when`, `unless`, `compensateWith`, les mutateurs par étape et `default*()`, `rateLimit`, `maxConcurrent`, `send`, `shouldBeQueued`, `reverse`, `dispatchEvents`, `onFailure`, `onSuccess`, `onComplete`, `beforeEach`, `afterEach`, `onStepFailed`) et exécute le pipeline dans son destructeur.

| Méthode | Retour | Description |
|---------|--------|-------------|
| `cancel()` | `void` | Abandonner le dispatch : le destructeur ne fait alors plus rien. |

## Trait `InteractsWithPipeline`

| Méthode | Retour | Description |
|---------|--------|-------------|
| `pipelineContext()` | `?PipelineContext` | Le `PipelineContext` en direct quand le job s'exécute dans un pipeline avec un contexte, `null` sinon. |
| `hasPipelineContext()` | `bool` | `true` quand un contexte non null est disponible, `false` pour un dispatch standalone ou un pipeline sans `->send(...)`. |
| `failureContext()` | `?FailureContext` | Snapshot du dernier échec enregistré sur le manifest, ou `null` si aucun échec n'a été enregistré ou si le job s'exécute en dehors d'un pipeline. Accesseur parallèle à `pipelineContext()`. |

## Contrat `CompensableJob`

Interface optionnelle que les jobs de compensation peuvent implémenter en alternative au pattern trait `InteractsWithPipeline`.

| Méthode | Retour | Description |
|---------|--------|-------------|
| `compensate(PipelineContext $context)` | `void` | Hook de rollback invoqué par l'exécuteur. Une implémentation peut élargir la signature à `compensate(PipelineContext $context, ?FailureContext $failure = null)` : l'exécuteur détecte le second paramètre par réflexion et transmet alors le snapshot d'échec. |

## `FailureContext`

Value object readonly construit depuis le manifest au moment de l'invocation.

| Propriété | Type | Description |
|-----------|------|-------------|
| `failedStepClass` | `string` | FQCN de l'étape fautive. |
| `failedStepIndex` | `int` | Index (base zéro) de l'étape fautive. |
| `exception` | `?\Throwable` | Throwable d'origine (non null en sync, toujours null en queued, car un `Throwable` vivant n'est pas sérialisé au passage de la queue). |

| Méthode | Retour | Description |
|---------|--------|-------------|
| `FailureContext::fromManifest(PipelineManifest $manifest)` | `?self` | Construire un snapshot depuis le manifest, ou `null` si aucun échec n'a été enregistré (`failedStepClass === null`). |

## Enum `FailStrategy`

| Cas | Signification |
|-----|---------------|
| `StopImmediately` | Défaut. Relance sous forme de `StepExecutionFailed` (sync) ou l'exception d'origine (queue, enregistrée dans `failed_jobs`), aucune compensation. |
| `StopAndCompensate` | Exécute la chaîne de compensation en ordre inverse, puis relance `StepExecutionFailed` (sync) ou l'exception d'origine (queue, enregistrée dans `failed_jobs`). |
| `SkipAndContinue` | Logue un avertissement, saute l'étape, continue. Aucune compensation. Ne lève pas. |

## `PipelineContext`

| Méthode | Retour | Description |
|---------|--------|-------------|
| `validateSerializable()` | `void` | Valider que toutes les propriétés peuvent être sérialisées pour le dispatch en queue. |

## `PipelineManifest`

| Propriété | Type | Description |
|-----------|------|-------------|
| `pipelineId` | `string` | Identifiant unique (UUID) pour cette exécution de pipeline. |
| `stepClasses` | `array<int, string>` | Liste ordonnée des noms de classes d'étapes. |
| `compensationMapping` | `array<string, string>` | Correspondance entre classe d'étape et classe de compensation. |
| `currentStepIndex` | `int` | Index de l'étape en cours d'exécution. |
| `completedSteps` | `array<int, string>` | Étapes qui ont été complétées avec succès. |
| `context` | `?PipelineContext` | L'objet contexte partagé. |
| `failStrategy` | `FailStrategy` | Stratégie d'échec du pipeline définie via `onFailure()`. |
| `failedStepClass` | `?string` | Nom de classe de la dernière étape fautive, ou `null` si aucun échec n'a été enregistré. |
| `failedStepIndex` | `?int` | Index (base zéro) de la dernière étape fautive, ou `null`. |
| `failureException` | `?\Throwable` | Throwable vivant de la dernière erreur (null en mode queue, car un `Throwable` vivant n'est pas sérialisé au passage de la queue). |

## Facade `Pipeline`

La facade `Pipeline` sert de proxy vers `JobPipeline` et ajoute la méthode `fake()` pour les tests.

| Méthode | Retour | Description |
|---------|--------|-------------|
| `make(array $jobs = [])` | `PipelineBuilder` | Identique à `JobPipeline::make()`. Retourne un `FakePipelineBuilder` une fois la facade fakée. |
| `dispatch(array $jobs = [])` | `PendingPipelineDispatch` | Identique à `JobPipeline::dispatch()`. |
| `listen(string $eventClass, array $jobs, ?Closure $send = null)` | `void` | Identique à `JobPipeline::listen()`. |
| `parallel(array $jobs)`, `nest(...)`, `branch(...)` | objets valeur | Identiques aux fabriques de `JobPipeline`. |
| `fake()` | `PipelineFake` | Remplacer le système de pipeline par un test double. Toutes les méthodes de `PipelineFake` ci dessous sont alors appelables sur la facade. |

## `PipelineFake`

Retourné par `Pipeline::fake()`. Voir [testing.md](testing.md).

| Méthode | Retour | Description |
|---------|--------|-------------|
| `recording()` | `static` | Passer en mode enregistrement : les étapes s'exécutent réellement et leurs effets sont enregistrés. |
| `isRecording()` | `bool` | Indique si le mode enregistrement est actif. |
| `make(array $jobs = [])` | `FakePipelineBuilder` | Builder qui enregistre le pipeline au lieu de le dispatcher. |
| `dispatch(array $jobs = [])` | `PendingPipelineDispatch` | Idem, avec le verbe dispatch. |
| `listen(string $eventClass, array $jobs, ?Closure $send = null)` | `void` | Enregistrer le pipeline dès l'appel, sans enregistrer d'event listener. |
| `recordedPipelines()` | `array<int, RecordedPipeline>` | Tous les pipelines enregistrés, dans l'ordre. |
| `getRecordedContext(?int $pipelineIndex = null)` | `?PipelineContext` | Contexte final d'un pipeline enregistré. |
| `getContextAfterStep(string $jobClass, ?int $pipelineIndex = null)` | `PipelineContext` | Snapshot du contexte pris après l'étape (mode enregistrement). |
| `reset()` | `void` | Oublier tous les pipelines enregistrés. |
| `assertPipelineRan(?Closure $callback = null)` | `void` | Au moins un pipeline a tourné. Avec un callback, au moins une `PipelineDefinition` enregistrée le fait retourner true. |
| `assertPipelineRanWith(array $expectedJobs)` | `void` | Un pipeline a tourné avec exactement ces étapes. |
| `assertNoPipelinesRan()` | `void` | Aucun pipeline n'a tourné. |
| `assertPipelineRanTimes(int $count)` | `void` | Exactement `$count` pipelines ont tourné. |
| `assertStepExecuted(string $jobClass, ?int $pipelineIndex = null)` | `void` | L'étape a tourné (mode enregistrement). |
| `assertStepNotExecuted(string $jobClass, ?int $pipelineIndex = null)` | `void` | L'étape n'a pas tourné. |
| `assertStepsExecutedInOrder(array $expectedJobs, ?int $pipelineIndex = null)` | `void` | Ces étapes ont tourné dans cet ordre. |
| `assertParallelGroupExecuted(array $expectedStepClasses, ?int $pipelineIndex = null)` | `void` | Un groupe parallèle avec ces sous étapes fait partie du pipeline. |
| `assertNestedPipelineExecuted(array $expectedStepClasses, ?string $name = null, ?int $pipelineIndex = null)` | `void` | Un sous pipeline avec ces étapes (et ce nom, s'il est fourni) fait partie du pipeline. |
| `assertConditionalBranchExecuted(array $expectedKeys, ?string $name = null, ?int $pipelineIndex = null)` | `void` | Une branche avec ces clés (et ce nom, s'il est fourni) fait partie du pipeline. |
| `assertContextHas(string $property, mixed $expected, ?int $pipelineIndex = null)` | `void` | La propriété du contexte final vaut `$expected`. |
| `assertContext(Closure $callback, ?int $pipelineIndex = null)` | `void` | Le callback retourne true pour le contexte final. |
| `assertCompensationWasTriggered(?int $pipelineIndex = null)` | `void` | La compensation a tourné. |
| `assertCompensationNotTriggered(?int $pipelineIndex = null)` | `void` | La compensation n'a pas tourné. |
| `assertCompensationRan(string $jobClass, ?int $pipelineIndex = null)` | `void` | Ce job de compensation a tourné. |
| `assertCompensationNotRan(string $jobClass, ?int $pipelineIndex = null)` | `void` | Ce job de compensation n'a pas tourné. |
| `assertCompensationExecutedInOrder(array $expectedJobs, ?int $pipelineIndex = null)` | `void` | Ces jobs de compensation ont tourné dans cet ordre. |

`PipelineFake::recordPipeline()` est appelée par `FakePipelineBuilder` et marquée `@internal`. Elle ne fait pas partie de l'API publique.

## Exceptions

| Exception | Quand |
|-----------|-------|
| `PipelineException` | Classe de base de toutes les exceptions ci dessous. Attrapez la pour traiter n'importe quel échec du package. |
| `InvalidPipelineDefinition` | La définition du pipeline est invalide : aucune étape, un mutateur par étape ou `compensateWith()` appelé avant toute étape ou sur un groupe, une valeur par étape invalide, un groupe parallèle ou une branche vide, une composition interdite (parallèle dans un parallèle ou une branche, par exemple), une clé de branche inconnue ou vide, un sélecteur ou résolveur de clé qui retourne une mauvaise valeur, ou une classe d'étape sans `handle()` / `__invoke()`. |
| `StepExecutionFailed` | Une étape a levé une exception durant l'exécution synchrone. Encapsule l'exception originale. Quand un callback au niveau pipeline (`onFailure(Closure)` ou `onComplete`) lève sur la branche d'échec, `StepExecutionFailed::forCallbackFailure()` produit un variant qui préserve l'exception d'étape originale dans `$originalStepException`. |
| `ContextSerializationFailed` | Le contexte contient des propriétés non sérialisables (closures, ressources, classes anonymes). |
| `UnsupportedQueueInteraction` | Une étape ou une compensation appelle `release()`. |
| `CompensationFailed` | Classe d'exception de base pour les échecs de rollback. Disponible pour le code utilisateur qui souhaite lever une exception typée depuis un job de compensation. |
| `PipelineThrottled` | Quota `rateLimit()` épuisé à l'admission. Porte `key`, `retryAfter` (secondes), `max` et `perSeconds`. |
| `PipelineConcurrencyLimitExceeded` | Limite `maxConcurrent()` atteinte à l'admission. Porte `key` et `limit`. |

## Events

| Event | Quand |
|-------|-------|
| `Vherbaut\LaravelPipelineJobs\Events\CompensationFailed` | Dispatché inconditionnellement quand un job de compensation lève (catch best effort en sync, hook `failed()` en queued). Porte `pipelineId`, `compensationClass`, `failedStepClass`, `originalException` (null en queued), `compensationException`. |
| `Vherbaut\LaravelPipelineJobs\Events\PipelineStepCompleted` | Après chaque étape réussie, quand `dispatchEvents()` est actif. Porte `pipelineId`, `context`, `stepIndex`, `stepClass`. |
| `Vherbaut\LaravelPipelineJobs\Events\PipelineStepFailed` | Quand une étape échoue, quand `dispatchEvents()` est actif. Porte `pipelineId`, `context`, `stepIndex`, `stepClass`, `exception`. |
| `Vherbaut\LaravelPipelineJobs\Events\PipelineCompleted` | Une fois à la fin de l'exécution (succès ou échec), quand `dispatchEvents()` est actif. Porte `pipelineId`, `context`. |

Voir [pipeline-events.md](pipeline-events.md) pour l'ordre entre événements et hooks.
