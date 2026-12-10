import type { SVGAttributes } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg {...props} viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg">
            <g
                fill="none"
                stroke="currentColor"
                strokeWidth="3.2"
                strokeLinecap="round"
            >
                <path d="M17.91 5.17A11 11 0 0 1 26.34 19.76" />
                <path d="M24.43 23.07A11 11 0 0 1 7.57 23.07" />
                <path d="M5.66 19.76A11 11 0 0 1 14.09 5.17" />
            </g>
            <circle cx="16" cy="16" r="4.2" fill="currentColor" />
        </svg>
    );
}
