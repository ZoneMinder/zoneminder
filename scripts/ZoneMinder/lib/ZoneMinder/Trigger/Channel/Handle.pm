# ==========================================================================
#
# ZoneMinder Trigger Channel Handle Module, $Date$, $Revision$
# Copyright (C) 2001-2008  Philip Coombes
#
# This program is free software; you can redistribute it and/or
# modify it under the terms of the GNU General Public License
# as published by the Free Software Foundation; either version 2
# of the License, or (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program; if not, write to the Free Software
# Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
#
# ==========================================================================
#
# This module contains the class definition of the handle based trigger channel
# class
#
package ZoneMinder::Trigger::Channel::Handle;

use 5.006;
use strict;
use warnings;

require ZoneMinder::Base;
require ZoneMinder::Trigger::Channel;

our @ISA = qw(ZoneMinder::Trigger::Channel);

our $VERSION = $ZoneMinder::Base::VERSION;

# ==========================================================================
#
# Base class for handle based trigger channels
#
# ==========================================================================

use ZoneMinder::Logger qw(:all);
use POSIX;

sub new
{
    my $class = shift;
    my $port = shift;
    my $self = ZoneMinder::Trigger::Channel->new();
    $self->{handle} = undef;
    bless( $self, $class );
    return $self;
}

sub spawns
{
    return( undef );
}

sub close
{
    my $self = shift;
    close( $self->{handle} );
    $self->{state} = 'closed';
    $self->{handle} = undef;
}

sub read
{
    my $self = shift;
    my $buffer;
    my $nbytes = sysread( $self->{handle}, $buffer, POSIX::BUFSIZ );
    if ( !$nbytes )
    {
        return( undef );
    }
    Debug( "Read '$buffer' ($nbytes bytes)\n" );
    return( $buffer );
}

sub write
{
    my $self = shift;
    my $buffer = shift;
    my $nbytes = syswrite( $self->{handle}, $buffer );
    if ( !defined( $nbytes) || $nbytes < length($buffer) )
    {
        Error( "Unable to write buffer '".$buffer
               .", expected "
               .length($buffer)
               ." bytes, sent "
               .($nbytes?$nbytes:'undefined')
               .": $!\n"
        );
        return( undef );
    }
    Debug( "Wrote '$buffer' ($nbytes bytes)\n" );
    return( !undef );
}

sub fileno
{
    my $self = shift;
    return( defined($self->{handle})?fileno($self->{handle}):-1 );
}

1;
__END__
=head1 NAME

ZoneMinder::Trigger::Channel::Handle - base class for handle based trigger channels

=head1 DESCRIPTION

Base class for the trigger channels that read from and write to a file handle.
See zmtrigger.pl.

=head1 AUTHOR

Philip Coombes, E<lt>philip.coombes@zoneminder.comE<gt>

=head1 COPYRIGHT AND LICENSE

Copyright (C) 2001-2008  Philip Coombes

This library is free software; you can redistribute it and/or modify
it under the same terms as Perl itself, either Perl version 5.8.3 or,
at your option, any later version of Perl 5 you may have available.


=cut
