import { usePage } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { BrandHeader } from '@/components/brand-header';
import { NavMain } from '@/components/panel/nav-main';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes/panel';

export function AppSidebar({ ...props }: ComponentProps<typeof Sidebar>) {
    const { navigation = [] } = usePage().props;

    return (
        <Sidebar collapsible="icon" {...props}>
            <SidebarHeader className="h-16 justify-center border-b border-sidebar-border bg-white">
                <BrandHeader href={dashboard()} />
            </SidebarHeader>

            <SidebarContent>
                {navigation
                    // Yalnız görünür öğesi olan gruplar (sidebar => false öğeler bölüm menüsü içindir).
                    .filter((group) =>
                        group.items.some((item) => item.sidebar !== false),
                    )
                    .map((group) => (
                        <NavMain
                            key={group.key}
                            label={group.label}
                            items={group.items}
                        />
                    ))}
            </SidebarContent>
        </Sidebar>
    );
}
