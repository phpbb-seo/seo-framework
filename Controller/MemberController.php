<?php
declare(strict_types=1);

namespace phpbbseo\framework\Controller;

use phpbb\request\request_interface;
use phpbb\user;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves member profile (/member/{slug}-{id}/) and group (/group/{slug}-{id}/) SEO URLs
 * natively through phpBB's Symfony front controller (app.php) by delegating execution
 * directly to core memberlist for 100% parity across ACL, inactive accounts, hidden groups,
 * profile fields, zebra controls, sorting/pagination, and all core events.
 */
class MemberController
{
	public function __construct(
		private readonly user $user,
		private readonly request_interface $request,
		private readonly CorePageDelegate $coreDelegate,
		private readonly string $phpExt = 'php'
	) {
	}

	public function profile(int $id): Response
	{
		$this->request->overwrite('mode', 'viewprofile', request_interface::GET);
		$this->request->overwrite('u', $id, request_interface::GET);
		$this->request->overwrite('mode', 'viewprofile', request_interface::REQUEST);
		$this->request->overwrite('u', $id, request_interface::REQUEST);

		$script = 'memberlist.' . $this->phpExt;
		$this->coreDelegate->syncUserPage($this->user, $script, [
			'mode' => 'viewprofile',
			'u'    => $id,
		]);

		return $this->coreDelegate->execute($script);
	}

	public function group(int $id): Response
	{
		$this->request->overwrite('mode', 'group', request_interface::GET);
		$this->request->overwrite('g', $id, request_interface::GET);
		$this->request->overwrite('mode', 'group', request_interface::REQUEST);
		$this->request->overwrite('g', $id, request_interface::REQUEST);

		$start = $this->request->variable('start', 0);
		$script = 'memberlist.' . $this->phpExt;
		$this->coreDelegate->syncUserPage($this->user, $script, [
			'mode'  => 'group',
			'g'     => $id,
			'start' => $start > 0 ? $start : null,
		]);

		return $this->coreDelegate->execute($script);
	}
}
