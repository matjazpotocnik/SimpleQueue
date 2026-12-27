<?php namespace ProcessWire;

use SimpleWire\Queue\DatabaseDriver;
use SimpleWire\Queue\FileDriver;
use SimpleWire\Queue\Job;
use SimpleWire\Queue\Queue;

class ProcessSimpleQueue extends Process {
	/** @return array<string, string|array<array-key, string>> */
	public static function getModuleInfo(): array {
		return [
			'title' => 'SimpleQueue Dashboard',
			'summary' => 'Inspect jobs and pause or resume SimpleQueue processing.',
			'version' => '0.1.2',
			'icon' => 'tasks',
			'requires' => ['SimpleQueue'],
			'author' => 'Matjaž Potočnik, AI',
			'href' => 'https://github.com/matjazpotocnik/SimpleQueue',
			'page' => ['name' => 'simple-queue',
								 'parent' => 'setup',
								 'title' => 'SimpleQueue',
								],
		];
	}

	public function ___execute(): string {
		$wire = $this->wire();
		if(!$wire->user->isSuperuser()) throw new WirePermissionException('Only superusers can manage SimpleQueue.');
		$queue = $wire->wire('simplequeue');
		if(!$queue instanceof Queue) throw new WireException('SimpleQueue is not available.');

		$url = $wire->page->url;
		$labels = ['completed' => 'Completed', 'pending' => 'Pending', 'processing' => 'Processing', 'failed' => 'Failed'];
		$status = $wire->input->get('status');
		if(!is_string($status) || !isset($labels[$status])) $status = 'completed';
		$driver = $queue->driver;
		$canFilter = $driver instanceof FileDriver || $driver instanceof DatabaseDriver;
		$handler = $wire->input->get('handler');
		if(!$canFilter || !is_string($handler) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $handler)) $handler = null;
		$handlerQuery = $handler === null ? '' : '&handler=' . rawurlencode($handler);
		$statusUrl = $url . '?status=' . $status;
		$viewUrl = $statusUrl . $handlerQuery;
		if($wire->input->requestMethod('POST')) {
			$wire->session->CSRF->validate();
			$action = $wire->input->post('queue_action');
			if($action === 'pause') $queue->pause();
			elseif($action === 'resume') $queue->resume();
			elseif($action === 'run') $this->runPendingJobs($queue);
			else throw new WireException('Unknown queue action.');
			$wire->session->redirect($viewUrl, 303);
		}

		$counts = array_filter($queue->stats(), 'is_int');
		$paused = $queue->isPaused();
		$state = match(true) {
			$paused => 'Paused',
			!empty($counts['processing']) => 'Processing',
			!empty($counts['pending']) => 'Waiting',
			default => 'Idle',
		};
		$control = $wire->modules->get('InputfieldSubmit');
		$control->name = 'queue_action';
		$control->id = 'SimpleQueueToggle';
		$control->value = $paused ? 'resume' : 'pause';
		$control->text = $paused ? 'Resume processing' : 'Pause processing';
		$control->icon = $paused ? 'play' : 'pause';
		if(!$paused) $control->setSecondary();

		$run = $wire->modules->get('InputfieldSubmit');
		$run->name = 'queue_action';
		$run->id = 'SimpleQueueRunPending';
		$run->value = 'run';
		$run->text = 'Run pending jobs';
		$run->icon = 'play';
		if(($counts['pending'] ?? 0) === 0) $run->setSecondary();

		$settings = $wire->modules->get('InputfieldButton');
		$settings->value = 'Module settings';
		$settings->href = $wire->config->urls->admin . 'module/edit?name=SimpleQueue';
		$settings->icon = 'cog';
		$settings->aclass = 'simplequeue-settings-link';
		$settings->setSecondary();
		$form = $wire->modules->get('InputfieldForm');
		$form->id = 'SimpleQueueActions';
		$form->action = $viewUrl;
		$buttons = $paused ? [$control] : [$run, $control];
		$stateClass = $paused ? 'NoticeWarning uk-text-warning' : 'NoticeMessage uk-text-success';
		$buttons[0]->prependMarkup = '<span class="simplequeue-state">Queue: <strong class="' . $stateClass . '">' . $state . '</strong></span> ';
		foreach($buttons as $button) {
			$form->add($button);
		}

		$view = null;
		if($handler !== null && ($driver instanceof FileDriver || $driver instanceof DatabaseDriver)) {
			$view = $driver->inspectHandler($handler, $status, 50);
		}
		$visibleCounts = $view['counts'] ?? $counts;
		$tabs = [];
		foreach($labels as $key => $label) {
			$link = $wire->sanitizer->entities($url . '?status=' . $key . $handlerQuery);
			$current = $status === $key ? ' class="on" aria-current="page"' : '';
			$tabs['simple-queue-' . $key] = '<a href="' . $link . '"' . $current . '>' . $label . ' (' . ($visibleCounts[$key] ?? 0) . ')</a>';
		}
		return '<div class="simplequeue-settings">' . $settings->render() . '</div>' . $form->render()
			. $this->renderHandlers($statusUrl, $handler, $canFilter)
			. $wire->modules->get('JqueryWireTabs')->renderTabList($tabs, ['id' => 'simplequeue-tabs'])
			. $this->renderJobs($queue, $status, $labels[$status], $visibleCounts[$status] ?? 0, $view['jobs'] ?? null);
	}

	private function renderHandlers(string $statusUrl, ?string $selected, bool $canFilter): string {
		$wire = $this->wire();
		$directory = $wire->config->paths->site . 'jobs/';
		$table = $wire->modules->get('MarkupAdminDataTable');
		$table->headerRow(['Handler file', 'Modified']);
		$count = 0;
		foreach(glob($directory . '*.php') ?: [] as $file) {
			$name = basename($file);
			if(!is_file($file) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\.php$/D', $name)) continue;
			$handler = substr($name, 0, -4);
			$cell = $canFilter && $handler !== $selected
				? [$name => $statusUrl . '&handler=' . rawurlencode($handler)]
				: $name;
			$modified = @filemtime($file);
			$table->row([$cell, $this->formatTime($modified === false ? null : $modified)]);
			$count++;
		}
		$markup = $wire->modules->get('InputfieldMarkup');
		$markup->name = 'simpleQueueHandlers';
		$markup->label = 'Job handlers (' . $count . ')' . ($selected === null ? '' : ': ' . $selected . '.php');
		$markup->collapsed = Inputfield::collapsedYes;
		$markup->markupText = $count ? $table->render() : 'No job handler files found.';
		if($selected !== null) {
			$reset = $wire->modules->get('InputfieldButton');
			$reset->value = 'All handlers';
			$reset->href = $statusUrl;
			$reset->setSecondary();
			$markup->markupText .= $reset->render();
		}
		$wrapper = $wire->modules->get('InputfieldWrapper');
		$wrapper->add($markup);
		return $wrapper->render();
	}

	private function runPendingJobs(Queue $queue): void {
		if($queue->isPaused()) {
			$this->warning('Resume the queue before running pending jobs.');
			return;
		}
		$queue->deferLazyCron();
		$limit = filter_var($this->wire()->modules->getConfig('SimpleQueue', 'queue_jobsPerRun'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$result = $queue->process($limit === false ? 10 : $limit);
		if(is_string($result['message'] ?? null)) {
			$this->warning($result['message']);
			return;
		}
		$counts = array_filter($result, 'is_int');
		$this->message(sprintf('Processed %d jobs: %d completed, %d failed permanently.', $counts['processed'] ?? 0, $counts['succeeded'] ?? 0, $counts['failed'] ?? 0));
		if(($counts['processed'] ?? 0) > ($counts['succeeded'] ?? 0) || !empty($result['errors'])) {
			$this->warning('Some jobs failed. Check the queue log for details.');
		}
	}

	/** @param list<Job>|null $jobs */
	private function renderJobs(Queue $queue, string $status, string $label, int $count, ?array $jobs): string {
		$jobs ??= match($status) {
			'processing' => $queue->processing(50),
			'completed' => $queue->completed(50),
			'failed' => $queue->failed(50),
			default => $queue->pending(50),
		};
		if(!$jobs) {
			$message = $count > 0 ? 'No displayable ' . strtolower($label) . ' jobs.' : 'No ' . strtolower($label) . ' jobs.';
			return '<div class="pw-table-responsive uk-overflow-auto simplequeue-empty"><p>' . $message . '</p></div>';
		}
		$table = $this->wire()->modules->get('MarkupAdminDataTable');
		$table->headerRow(['Job ID', 'Handler', 'Attempts', 'Queued', match($status) {
			'pending' => 'Ready from',
			'processing' => 'Started',
			default => 'Processed',
		}]);
		$shown = 0;
		foreach($jobs as $job) {
			if(!$job instanceof Job) continue;
			$fields = $job->toArray();
			$id = $fields['id'] ?? null;
			$handler = $fields['handler'] ?? null;
			$attempts = $fields['attempts'] ?? null;
			$maxAttempts = $fields['max_attempts'] ?? null;
			$createdAt = $fields['created_at'] ?? null;
			$displayTime = $fields[$status === 'pending' ? 'execute_at' : 'processed_at'] ?? null;
			if(!is_string($id) || !is_string($handler) || !is_int($attempts) || !is_int($maxAttempts) || !is_int($createdAt)) continue;
			$table->row([
				$id,
				$handler,
				$attempts . ' / ' . $maxAttempts,
				$this->formatTime($createdAt),
				$this->formatTime(is_int($displayTime) ? $displayTime : null),
			]);
			$shown++;
		}
		if(!$shown) return '<p>No displayable ' . strtolower($label) . ' jobs.</p>';
		$table->setCaption($count > $shown
			? 'Showing the newest ' . $shown . ' of ' . $count . ' ' . strtolower($label) . ' jobs'
			: 'Showing ' . $shown . ' of ' . $count . ' ' . strtolower($label) . ' jobs');
		return $table->render();
	}

	private function formatTime(?int $timestamp): string {
		return $timestamp === null ? '-' : date('Y-m-d H:i:s', $timestamp);
	}
}
