<?php

namespace App\Policies;

use App\Models\LearningDomain;
use App\Models\User;

/**
 * Institution-scoped authorization for curriculum learning domains.
 *  - super_admin: full access (including global domains where institution_id is null).
 *  - admin / manager: manage domains of their own institution; view global + own institution domains.
 *  - teacher: view global + own institution domains.
 */
class LearningDomainPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isManager() || $user->isTeacher();
    }

    public function view(User $user, LearningDomain $domain): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        return $domain->institution_id === null
            || ($user->institution_id !== null && (int) $domain->institution_id === (int) $user->institution_id);
    }

    public function create(User $user): bool
    {
        return ($user->isAdmin() || $user->isManager()) && $user->institution_id !== null;
    }

    public function update(User $user, LearningDomain $domain): bool
    {
        return ($user->isAdmin() || $user->isManager())
            && $user->institution_id !== null
            && $domain->institution_id !== null
            && (int) $domain->institution_id === (int) $user->institution_id;
    }

    public function delete(User $user, LearningDomain $domain): bool
    {
        return $this->update($user, $domain);
    }
}
