<?php
namespace OWA\Module\Base\Classes\AutoUpdate;

/**
 * Whether OWA runs from a version control checkout. Updating a checkout is
 * git's job (or svn's), and copying a release over one would leave its
 * working tree dirty.
 *
 * A .git, .svn, .hg or .bzr, as a directory or a file (a git worktree or
 * submodule has a .git file), in the OWA directory or any directory above it.
 * A parent that cannot be read is passed over.
 *
 * OWA_AUTO_UPDATE_IGNORE_PARENT_VCS passes over the directories above, for an
 * OWA directory a parent repository ignores (a site kept in git with OWA in a
 * git-ignored folder). One in the OWA directory itself always counts.
 */
class Vcs {

    const MARKERS = [ '.git', '.svn', '.hg', '.bzr' ];

    /**
     * The checkout that stops automatic updates and cmd=core-install, by the
     * auto_update_ignore_parent_vcs setting.
     *
     * @param  string    $dir
     * @param  bool|null $ignore_parents null reads the setting
     * @return string|null the marker found, or null
     */
    public static function blocking( $dir, $ignore_parents = null ) {

        $ignore_parents ??= (bool) \OWA\Core\CoreAPI::getSetting( 'base', 'auto_update_ignore_parent_vcs' );

        return self::checkout( $dir, ! $ignore_parents );
    }

    /**
     * @param  string $dir
     * @param  bool   $parents whether the directories above count too
     * @return string|null the marker found, or null
     */
    public static function checkout( $dir, $parents = true ) {

        $dir = rtrim( (string) ( realpath( (string) $dir ) ?: $dir ), '/' );

        while ( true ) {

            foreach ( self::MARKERS as $marker ) {

                $path = ( $dir === '' ? '' : $dir ) . '/' . $marker;

                if ( @file_exists( $path ) ) {

                    return $path;
                }
            }

            if ( ! $parents || $dir === '' || $dir === '/' ) {

                return null;
            }

            $dir = dirname( $dir );
            $dir = $dir === '/' ? '' : $dir;
        }
    }
}
