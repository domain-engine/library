#!/usr/bin/env python3
"""
Mutation check: breaks one rule of the library at a time and expects the test suite to fail.

Every entry replaces a piece of source code that implements a rule; a mutation that leaves the suite green
("SURVIVED") means that rule is untested. Each mutation is linted first, so an invalid mutant is reported
instead of being counted as caught. Sources are always restored.

Usage (from anywhere; needs Docker with php:8.2-cli and a host `php` for linting):

    python3 spec/tools/mutation-check.py

When code changes, an entry may report "NOT APPLIED": update its search text to the new code.
"""
import os
import subprocess
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
PI = 'src/Workflow/Process/ProcessInstance.php'
PD = 'src/Workflow/Process/ProcessDefinition.php'
PH = 'src/Workflow/Process/ProcessHandler.php'
CO = 'src/Workflow/Process/Correlation.php'
T = 'throw ProcessContractViolation::'

MUTATIONS = [
 (PI,"if ($completes || !$this->definition->hasSteps()) {","if ($completes) {",'policies do not complete by themselves'),
 (PI,"if ($completes || !$this->definition->hasSteps()) {","if (!$this->definition->hasSteps()) {",'a Completion does not complete'),
 (PI,"            $this->status = ProcessStatus::Failed;\n            $this->correlations = $correlationsBefore;","            $this->correlations = $correlationsBefore;",'failure does not fail the process'),
 (PI,"            $this->correlations = $correlationsBefore;\n","",'failure keeps correlations'),
 (PI,"            $this->handling = null;\n            $this->lastHandled = $handler;","            $this->lastHandled = $handler;",'handling not reset'),
 (PI,"            $this->lastHandled = $handler;\n","",'last handled not kept'),
 (PI,"if (null !== $this->handling) {\n            "+T+"reentered","if (false) {\n            "+T+"reentered",'re-entry allowed'),
 (PI,"if (ProcessStatus::Failed === $this->status) {\n            "+T+"failed(","if (false) {\n            "+T+"failed(",'failed process accepts events'),
 (PI,"if (ProcessStatus::Completed === $this->status) {\n            "+T+"completed","if (false) {\n            "+T+"completed",'completed process accepts events'),
 (PI,"if ($handler->starts && ProcessStatus::NotStarted !== $this->status) {","if (false) {",'restart allowed'),
 (PI,"if (!$handler->starts && ProcessStatus::NotStarted === $this->status) {","if (false) {",'step before start allowed'),
 (PI,"if (null === $carried) {\n            "+T+"carriesNoCorrelation","if (false) {\n            "+T+"carriesNoCorrelation",'event without correlation value accepted'),
 (PI,"if (!$own->equals($carried)) {","if (false) {",'correlation mismatch accepted'),
 (PI,"if (null !== $own && !$own->equals($correlation)) {","if (false) {",'correlation may change'),
 (PI,"$this->messages = [];\n\n        return $messages;","return $messages;",'release does not forget'),
 (PI,"        if (null !== $carried) {\n            $this->remember($carried);","        if (false) {\n            $this->remember($carried);",'start does not correlate'),
 (PI,"        $this->status = ProcessStatus::Running;\n\n        if (null !== $carried)","        if (null !== $carried)",'start does not mark running'),
 (PI,"            && $this->correlations[$correlation->property]->equals($correlation);",";",'any value of a property correlates'),
 (PI,"            foreach ($this->definition->correlationsOf($this->process) as $correlation) {\n                $this->remember($correlation);\n            }\n","",'correlations held by properties ignored'),
 (PI,"            return [$returned->messages, true];","            return [[], true];",'messages of a Completion dropped'),
 (PI,"            return [[$returned], false];","            return [[], false];",'a returned message dropped'),
 (PI,"            return [$this->yieldedBy($handler, $returned), false];","            return [[], false];",'a generator handler never runs'),
 (PI,"            if (!$decision instanceof Command && !$decision instanceof IntegrationEvent) {","            if (false) {",'a yielded non-message accepted'),
 (PI,"        if (null !== $decisions->getReturn()) {","        if (false) {",'a value returned by a generator handler accepted'),
 (PI,"if (!$this->definition->persistent) {","if (false) {",'non-persistent process stored'),
 (PI,"if (ProcessStatus::Running !== $this->status) {\n            "+T+"notRunning","if (false) {\n            "+T+"notRunning",'not running process stored'),
 (PI,"if ([] !== $this->messages) {","if (false) {",'unreleased messages stored'),
 (PI,"if ([] === array_intersect(array_keys($this->correlations), $this->definition->correlatedStepProperties())) {","if (false) {",'unfindable process stored'),
 (PI,"if ($process::class !== $snapshot->process) {","if (false) {",'foreign snapshot restored'),
 (PI,"        foreach ($snapshot->correlations as $correlation) {\n            $instance->remember($correlation);\n        }\n","",'restore loses correlations'),
 (PI,"        $instance->definition->restoreState($process, $snapshot->state);\n","",'restore loses state'),
 (PI,"        $instance->status = ProcessStatus::Running;\n        $instance->restored = true;","        $instance->restored = true;",'restored process not running'),
 (PI,"if (ProcessStatus::Failed === $this->status) {\n            throw ProcessContractViolation::failedInsteadOfCompleting","if (false) {\n            throw ProcessContractViolation::failedInsteadOfCompleting",'failed process told to return a Completion'),
 (PD,"if (null !== $alreadyHandledBy) {","if (false) {",'event handled twice allowed'),
 (PD,"if (!$method->isPublic() || $method->isStatic()) {","if ($method->isStatic()) {",'non-public handler allowed'),
 (PD,"if (!$definition->hasStart()) {","if (false) {",'process without start allowed'),
 (PD,"if (count($markers) > 1) {","if (false) {",'start and step on one method allowed'),
 (PD,"if (null !== $marker->correlate) {\n            self::assertCorrelationProperty","if (false) {\n            self::assertCorrelationProperty",'unknown correlation property allowed'),
 (PD,"if ($event->isInterface() || $event->isAbstract()) {","if (false) {",'abstract event type allowed'),
 (PD,"            $marker instanceof Start,\n            $marker->correlate,\n            completes:","            true,\n            $marker->correlate,\n            completes:",'every handler starts'),
 (PD,"            $marker instanceof Start,\n            $marker->correlate,\n            completes:","            $marker instanceof Start,\n            null,\n            completes:",'correlation declarations ignored'),
 (PD,"if ($process->isAbstract() || [] === $process->getAttributes(Process::class)) {","if ($process->isAbstract()) {",'class without #[Process] accepted'),
 (PD,"if ($process->isAbstract() || [] === $process->getAttributes(Process::class)) {","if ([] === $process->getAttributes(Process::class)) {",'abstract process accepted'),
 (PD,"if ($definition->hasSteps() && !$definition->canComplete()) {","if (false) {",'process that never completes accepted'),
 (PD,"        if (is_a($name, Completion::class, true)) {\n            return true;","        if (false) {\n            return true;",'Completion in a return type ignored'),
 (PD,"if (is_a($name, Command::class, true) === is_a($name, IntegrationEvent::class, true)) {","if (false) {",'return type that is no message accepted'),
 (PD,"if ($type instanceof ReflectionNamedType && in_array(strtolower($type->getName()), ['iterable', 'generator'], true)) {","if (true) {",'generator of any return type accepted'),
 (PD,"        if ($method->isGenerator()) {\n            self::assertYieldingReturnType","        if (false) {\n            self::assertYieldingReturnType",'generator handlers not recognised'),
 (PD,"            if (null !== $property) {\n                $correlating[$handler->correlatesBy] = $property;","            if (false) {\n                $correlating[$handler->correlatesBy] = $property;",'property named like a correlation ignored'),
 (PD,"            if (!self::holdsState($property, $class)) {\n                throw InvalidProcessDefinition::correlatingPropertyNotState","            if (false) {\n                throw InvalidProcessDefinition::correlatingPropertyNotState",'dependency named like a correlation accepted'),
 (PD,"        foreach (self::hierarchyOf($process) as $class) {\n            if (!$class->hasProperty($name)","        foreach ([$process] as $class) {\n            if (!$class->hasProperty($name)",'correlating property of a parent ignored'),
 (PD,"            if (!$property->isInitialized($process)) {\n                continue;","            if (false) {\n                continue;",'uninitialized correlating property read'),
 (PD,"if ($persistent && [] === $definition->correlatedStepProperties()) {","if (false) {",'persistent without correlated step allowed'),
 (PD,"if (!$property->hasDefaultValue()) {","if (false) {",'state without default allowed'),
 (PD,"if (null !== $redeclared) {","if (false) {",'state declared twice allowed'),
 (PD,"if (!$property->isPrivate() && !$redeclared->isPrivate()) {","if (false) {",'redeclared inherited state rejected'),
 (PD,"        self::assertNoPrivateHandlerInParents($process);\n","",'private handler in a parent ignored'),
 (PD,"return $event->getName();","return $eventClass;",'miscased event type never matched'),
 (PD,"            && !$property->isPromoted()\n","",'dependencies stored as state'),
 (PD,"            && !$property->isReadOnly();",";",'readonly stored as state'),
 (PD,"            && !$property->isStatic()\n","",'static stored as state'),
 (PD,"foreach (self::hierarchyOf($process) as $class) {\n            foreach ($class->getProperties() as $property) {","foreach ([$process] as $class) {\n            foreach ($class->getProperties() as $property) {",'inherited state ignored'),
 (PD,"array_intersect_key($this->state, $state)","$this->state",'missing state key not tolerated'),
 (PD,"$persistent = self::isPersistent($process);","$persistent = false;",'persistent attribute ignored'),
 (PH,"if (null === $this->correlatesBy) {\n            return null;","if (true) {\n            return null;",'events carry no correlation'),
 (CO,"if ($value instanceof IntValue || $value instanceof StringValue) {","if (false) {",'value objects not supported'),
 (CO,"return $this->property === $other->property && $this->value === $other->value;","return $this->value === $other->value;",'property ignored in equality'),
 (CO,"if ('' === $identifier) {\n            return null;","if (false) {\n            return null;",'empty identifier accepted'),
 (CO,"if (null === $value) {\n            return null;","if (false) {\n            return null;",'null identifier not absent'),
 (PI,"        $this->assertNotHandling(__FUNCTION__);\n        $messages = $this->messages;","        $messages = $this->messages;",'releaseMessages allowed inside a handler'),
 (PI,"        $this->assertNotHandling(__FUNCTION__);\n\n        if (!$this->definition->persistent) {","        if (!$this->definition->persistent) {",'snapshot allowed inside a handler'),
 (PI,"if ([] === array_intersect(array_keys($this->correlations), $this->definition->correlatedStepProperties())) {","if ([] === $this->correlations) {",'any correlation makes a process findable'),
 (PI,"if (ProcessStatus::Failed === $this->status) {\n            throw ProcessContractViolation::failedBeforeStoring","if (false) {\n            throw ProcessContractViolation::failedBeforeStoring",'a failed process told it is not running'),
 (PI,"            !$this->restored,","            true,",'every snapshot is new'),
 (PI,"        $instance->restored = true;\n","",'a restored process snapshots as new'),
 (PI,"            !$this->restored,","            false,",'a retried snapshot is not new'),
 (PD,"                self::assertNotOverridingHandler($method);\n","",'unmarked override drops a handler'),
 ('src/Domain/Value/StringValue.php',"return strcmp($this->value, $other->value) < 0;","return $this->value < $other->value;",'numeric-looking strings ordered numerically'),
 (PD,"foreach (self::hierarchyOf($process) as $class) {\n            if ([] !== $class->getAttributes(Persistent::class)) {","foreach ([$process] as $class) {\n            if ([] !== $class->getAttributes(Persistent::class)) {",'#[Persistent] on a parent ignored'),
 ('tests/Workflow/Process/Synchronous/SynchronousProcessManagers.php',"                && $running->isCorrelatedWith($correlation),","                && $running->isCorrelatedWith($correlation) && !$running->hasCompleted(),",'completed process restored again from its stale snapshot'),
 (PI,"        return isset($this->correlations[$correlation->property])\n","        return ProcessStatus::Running === $this->status && isset($this->correlations[$correlation->property])\n",'a completed process loses its correlations'),
 ('tests/Workflow/Process/Synchronous/SynchronousProcessManagers.php',"        $this->running = [];\n","",'reset keeps the processes in memory of an aborted request'),
 ('tests/Workflow/Process/Synchronous/SynchronousProcessManagers.php',"        $this->dispatching = [];\n","",'reset keeps the dispatching processes of an aborted request'),
 ('tests/Workflow/Process/Store/InMemoryProcessStore.php',"if ($snapshot->new || (null !== $replaced && $replaced !== $index)) {","if (null !== $replaced && $replaced !== $index) {",'store overwrites a waiting process'),
 ('tests/Workflow/Process/Store/PdoProcessStore.php',"if ($snapshot->new || (null !== $replaced && $replaced !== $id)) {","if (null !== $replaced && $replaced !== $id) {",'PDO store overwrites a waiting process'),
 (PI,"        $this->assertCanHandle($handler);\n","",'lifecycle checked after the correlation'),
 ('tests/Workflow/Process/Store/PdoProcessStore.php',"['allowed_classes' => $this->stateClasses]","['allowed_classes' => true]",'PDO store restores objects of any class'),
 ('tests/Workflow/Process/Store/PdoProcessStore.php',"        self::assertRestored($state, $id);\n","",'PDO store hands over incomplete objects'),
 ('tests/Workflow/Process/Store/PdoProcessStore.php',"        $this->execute('DELETE FROM process_correlations WHERE snapshot_id = ?', [$id]);\n        $this->execute('DELETE FROM process_snapshots WHERE id = ?', [$id]);","        $this->execute('DELETE FROM process_snapshots WHERE id = ?', [$id]);",'PDO store keeps correlations of a removed process'),
 ('tests/Workflow/Process/Store/InMemoryProcessStore.php',"if ($snapshot->new || (null !== $replaced && $replaced !== $index)) {","if ($snapshot->new) {",'store lets a continued process take a correlation'),
 ('tests/Workflow/Process/Store/PdoProcessStore.php',"if ($snapshot->new || (null !== $replaced && $replaced !== $id)) {","if ($snapshot->new) {",'PDO store lets a continued process take a correlation'),
 ('tests/Workflow/Process/Store/PdoProcessStore.php',"if (!self::violatesConstraint($failure)) {","if (true) {",'PDO store leaks a concurrent key violation'),
 ('src/Workflow/Process/Exception/CorrelationConflict.php',"? ProcessAlreadyStored::for($snapshot->process, $taken)\n            : CorrelationTaken::for($snapshot->process, $taken);","? CorrelationTaken::for($snapshot->process, $taken)\n            : ProcessAlreadyStored::for($snapshot->process, $taken);",'a concurrent start confused with a taken correlation'),
 ('src/Domain/Value/IntValue.php',"if ($this::class !== $other::class) {","if (false) {",'int value objects of different types ordered'),
 ('src/Domain/Value/StringValue.php',"if ($this::class !== $other::class) {","if (false) {",'string value objects of different types ordered'),
 ('src/Domain/RecordsEvents.php',"        $this->recordedEvents = [];\n\n        return $events;","        return $events;",'released events not forgotten'),
 ('src/Workflow/Process/Exception/InvalidProcessDefinition.php',"If it is a dependency, promote it in the constructor or make it readonly.","",'no hint for a constructor-assigned dependency'),
]


def run_suite() -> str:
    output = subprocess.run(
        ['docker', 'run', '--rm', '-u', f'{os.getuid()}:{os.getgid()}', '-v', f'{ROOT}:/app', '-w', '/app',
         'php:8.2-cli', 'vendor/bin/phpunit'],
        capture_output=True, text=True,
    ).stdout
    summary = [line for line in output.splitlines() if line.startswith(('OK', 'Tests:'))]
    return summary[0] if summary else 'crashed'


def main() -> int:
    os.chdir(ROOT)
    survived = 0
    for path, original, mutant, rule in MUTATIONS:
        source = open(path).read()
        if source.count(original) != 1:
            print(f'NOT APPLIED  {rule}')
            continue
        open(path, 'w').write(source.replace(original, mutant))
        try:
            if 'No syntax errors' not in subprocess.run(['php', '-l', path], capture_output=True, text=True).stdout:
                print(f'INVALID PHP  {rule}')
                continue
            result = run_suite()
            caught = not result.startswith('OK')
            survived += not caught
            print(f"{'caught      ' if caught else 'SURVIVED    '} {rule}: {result}")
        finally:
            open(path, 'w').write(source)
    print(f'{len(MUTATIONS)} mutations, {survived} survived')
    return 1 if survived else 0


if __name__ == '__main__':
    sys.exit(main())
